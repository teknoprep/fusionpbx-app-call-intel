"""Agent identity (people, not extensions). A call is attributed to a person from the strongest evidence available:
  AI name from the transcript (ai_spoken / ai_context) > known staff name spoken in the greeting (spoken_known)
  > the extension's established person (extension_name, weak) > the extension's caller-id name (extension_name, weaker).
Extensions are only observations (v_pbx_ci_extension_people). Merges are reversible: nothing is moved, every lookup goes
through root_map(), split_person() just clears merged_into. Hooks never raise."""
import argparse, json, logging, os, sys
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from common import q, one, new_uuid, audit, log, norm_text
import agent_label

SPOKEN_EXT = True            # extension label + the agent says that same first name -> 'spoken_known' 0.75 (set False to disable)
STRONG = ("ai_spoken", "ai_context", "voice_match", "spoken_known", "manual")
RANK = {"manual": 9, "voice_match": 8, "ai_spoken": 3, "ai_context": 3, "spoken_known": 2, "extension_name": 1}


def _ok_name(name):
    n = str(name or "").strip()
    return agent_label.is_person(n) and norm_text(n) != norm_text(agent_label.NEUTRAL)


def _first(name):
    return agent_label._first(name)


# ---- people / roots -----------------------------------------------------------------------------------------------
def root_map(conn, domain_uuid):
    """person_uuid -> root person uuid (follows merged_into; cycles guarded)."""
    parent = {str(r["uuid"]): (str(r["merged_into"]) if r["merged_into"] else None)
              for r in q(conn, "select uuid, merged_into from v_pbx_ci_people where domain_uuid=%s", (domain_uuid,))}
    out = {}
    for u in parent:
        seen, cur = {u}, u
        while parent.get(cur) and parent[cur] in parent and parent[cur] not in seen:
            cur = parent[cur]
            seen.add(cur)
        out[u] = cur
    return out


def root_of(pmap, u):
    return pmap.get(str(u), str(u)) if u else None


def group_uuids(pmap, root):
    root = str(root)
    return [u for u, r in pmap.items() if r == root] or [root]


def _roster_name(conn, domain_uuid, name):
    """A single first name that matches exactly one roster full name becomes that full name."""
    if len(name.split()) != 1:
        return name
    f = _first(name)
    hits = {full for full in agent_label.staff(conn, domain_uuid) if agent_label.match(f, _first(full)) == "exact"}
    return hits.pop() if len(hits) == 1 else name


def _aliases(raw):
    if isinstance(raw, list):
        return [str(a) for a in raw if str(a).strip()]
    try:
        v = json.loads(raw or "[]")
        return [str(a) for a in v if str(a).strip()] if isinstance(v, list) else []
    except Exception:
        return []


def find_or_create_person(conn, domain_uuid, name, confirmed=False):
    """-> root person uuid (str). Finds merged-away people too (returns their root)."""
    name = " ".join(str(name or "").split())
    if not _ok_name(name):
        raise ValueError("not a person name: %r" % name)
    name = _roster_name(conn, domain_uuid, name)
    nn = norm_text(name)
    pmap = root_map(conn, domain_uuid)
    rows = q(conn, "select uuid, name, name_norm, merged_into, aliases from v_pbx_ci_people where domain_uuid=%s "
                   "order by (merged_into is not null), insert_date", (domain_uuid,))
    for r in rows:
        if r.get("name_norm") == nn or nn in [norm_text(a) for a in _aliases(r.get("aliases"))]:
            return root_of(pmap, r["uuid"])
    if len(name.split()) == 1:
        f = _first(name)
        roots = set()
        for r in q(conn, "select uuid, name from v_pbx_ci_people where domain_uuid=%s", (domain_uuid,)):
            if agent_label.match(f, _first(r["name"])) == "exact":
                roots.add(root_of(pmap, r["uuid"]))
        if len(roots) == 1:
            return roots.pop()
    u = new_uuid()
    q(conn, "insert into v_pbx_ci_people (uuid, domain_uuid, name, name_norm, confirmed) values (%s,%s,%s,%s,%s)",
      (u, domain_uuid, name, nn, bool(confirmed)))
    return u


# ---- per-call resolution ------------------------------------------------------------------------------------------
def _ext_person(conn, domain_uuid, ext, pmap):
    """Single person root established for an extension by strong/confirmed observations, else None."""
    rows = q(conn, "select person_uuid from v_pbx_ci_extension_people where domain_uuid=%s and extension=%s "
                   "and (source in ('spoken_known','ai_spoken','ai_context','manual') or confirmed)", (domain_uuid, ext))
    roots = {root_of(pmap, r["person_uuid"]) for r in rows}
    return roots.pop() if len(roots) == 1 else None


def _evidence(conn, call, tr, strong_only=False):
    """-> (name or person_uuid marker, source, confidence, evidence list) or None."""
    if tr:
        if tr.get("agent_person_source") in ("ai_spoken", "ai_context", "voice_match") and _ok_name(tr.get("agent_person")) \
                and float(tr.get("agent_person_confidence") or 0) >= 0.5:
            ev = tr.get("agent_person_evidence") or []
            return ("name", tr["agent_person"]), tr["agent_person_source"], float(tr["agent_person_confidence"]), ev if isinstance(ev, list) else [ev]
        if tr.get("agent_label_source") == "spoken_known" and _ok_name(tr.get("agent_label")):
            return ("name", tr["agent_label"]), "spoken_known", 0.85, [tr.get("agent_spoken_name")]
        if SPOKEN_EXT and tr.get("agent_label_source") == "extension" and tr.get("agent_spoken_name") and _ok_name(tr.get("agent_label")) \
                and len(str(tr["agent_spoken_name"]).strip()) > 1 \
                and agent_label.match(str(tr["agent_spoken_name"]).strip().lower(), _first(tr["agent_label"])) == "exact":
            return ("name", tr["agent_label"]), "spoken_known", 0.75, [tr.get("agent_spoken_name")]
    if strong_only or not call.get("agent_extension"):
        return None
    pmap = root_map(conn, call["domain_uuid"])
    p = _ext_person(conn, call["domain_uuid"], call["agent_extension"], pmap)
    if p:
        return ("uuid", p), "extension_name", 0.4, []
    n = agent_label.ext_name(conn, call)
    if _ok_name(n):
        return ("name", n), "extension_name", 0.25, []
    return None


def _upsert_obs(conn, call, person, source, conf, ev, count):
    ext = call.get("agent_extension")
    if not ext:
        return
    stamp = call.get("start_stamp")
    evj = json.dumps([e for e in ev if e][:3])
    q(conn, "insert into v_pbx_ci_extension_people (uuid, domain_uuid, extension, person_uuid, source, confidence, calls, evidence, first_seen, last_seen) "
            "values (%s,%s,%s,%s,%s,%s,%s,cast(%s as jsonb),%s,%s) on conflict (domain_uuid, extension, person_uuid) do update set "
            "calls = v_pbx_ci_extension_people.calls + %s, "
            "source = case when %s > (case v_pbx_ci_extension_people.source when 'manual' then 9 when 'voice_match' then 8 when 'ai_spoken' then 3 when 'ai_context' then 3 "
            "when 'spoken_known' then 2 else 1 end) then excluded.source else v_pbx_ci_extension_people.source end, "
            "confidence = greatest(coalesce(v_pbx_ci_extension_people.confidence,0), coalesce(excluded.confidence,0)), "
            "evidence = case when jsonb_array_length(v_pbx_ci_extension_people.evidence) < 5 and excluded.evidence <> '[]'::jsonb "
            "then v_pbx_ci_extension_people.evidence || excluded.evidence else v_pbx_ci_extension_people.evidence end, "
            "first_seen = least(v_pbx_ci_extension_people.first_seen, excluded.first_seen), last_seen = greatest(v_pbx_ci_extension_people.last_seen, excluded.last_seen), "
            "update_date = now()",
      (new_uuid(), call["domain_uuid"], ext, person, source, conf, 1 if count else 0, evj, stamp, stamp,
       1 if count else 0, RANK[source]))


def resolve_call(conn, call_uuid, force=False, strong_only=False):
    """Attribute the call to a person. Hook-safe. Returns (person_uuid, source, confidence) or None."""
    try:
        call = one(conn, "select * from v_pbx_ci_calls where uuid=%s", (call_uuid,))
        if not call or (call.get("person_source") == "manual" and not force):
            return None
        tr = one(conn, "select * from v_pbx_ci_transcripts where call_uuid=%s order by insert_date desc limit 1", (call_uuid,))
        ev = _evidence(conn, call, tr, strong_only)
        if not ev:
            return None
        (kind, val), source, conf, evid = ev
        old = call.get("person_source")
        if old and not force and RANK.get(old, 0) >= RANK[source]:
            return None                                           # never downgrade / churn an existing attribution
        person = val if kind == "uuid" else find_or_create_person(conn, call["domain_uuid"], val)
        q(conn, "update v_pbx_ci_calls set person_uuid=%s, person_source=%s, person_confidence=%s where uuid=%s",
          (person, source, conf, call_uuid))
        old_person = call.get("person_uuid")
        changed = old is None or old_person is None or str(old_person) != str(person)
        _upsert_obs(conn, call, person, source, conf, evid, count=changed)
        if old_person is not None and str(old_person) != str(person) and call.get("agent_extension"):
            q(conn, "update v_pbx_ci_extension_people set calls=greatest(calls-1,0), update_date=now() "
                    "where domain_uuid=%s and extension=%s and person_uuid=%s",
              (call["domain_uuid"], call["agent_extension"], old_person))
        return person, source, conf
    except Exception as e:                                        # noqa
        log.warning("identity failed for %s: %s", str(call_uuid)[:8], type(e).__name__)
        return None


# ---- merge / split ------------------------------------------------------------------------------------------------
def merge_person(conn, domain_uuid, from_uuid, to_uuid, actor, similarity=None, evidence=None, state="accepted"):
    pmap = root_map(conn, domain_uuid)
    f, t = root_of(pmap, from_uuid), root_of(pmap, to_uuid)
    if f == t:
        raise ValueError("same person")
    q(conn, "update v_pbx_ci_people set merged_into=%s, update_date=now() where uuid=%s and domain_uuid=%s", (t, f, domain_uuid))
    q(conn, "insert into v_pbx_ci_person_merges (uuid, domain_uuid, from_person, to_person, similarity, evidence, state, decided_at, decided_by) "
            "values (%s,%s,%s,%s,%s,cast(%s as jsonb),%s,now(),%s) on conflict (domain_uuid, from_person, to_person) do update set "
            "state=excluded.state, decided_at=now(), decided_by=excluded.decided_by, "
            "similarity=coalesce(excluded.similarity, v_pbx_ci_person_merges.similarity), evidence=excluded.evidence",
      (new_uuid(), domain_uuid, f, t, similarity, json.dumps(evidence or {}), state, actor))
    audit(conn, domain_uuid, "person_merge", f, {"into": t, "state": state, "similarity": similarity}, actor=actor)
    return f, t


def split_person(conn, domain_uuid, person_uuid, actor):
    q(conn, "update v_pbx_ci_people set merged_into=null, update_date=now() where uuid=%s and domain_uuid=%s", (person_uuid, domain_uuid))
    q(conn, "update v_pbx_ci_person_merges set state='split', decided_at=now(), decided_by=%s "
            "where domain_uuid=%s and from_person=%s and state in ('accepted','auto')", (actor, domain_uuid, person_uuid))
    audit(conn, domain_uuid, "person_split", person_uuid, {}, actor=actor)


# ---- seed ---------------------------------------------------------------------------------------------------------
def _domains(conn, domain_uuid=None):
    if domain_uuid:
        return [domain_uuid]
    return [str(r["domain_uuid"]) for r in q(conn, "select domain_uuid from v_pbx_ci_settings")]


def _cleanup_orphans(conn, d):
    return q(conn, "delete from v_pbx_ci_people p where p.domain_uuid=%s and not p.confirmed "
                   "and not exists (select 1 from v_pbx_ci_calls c where c.person_uuid=p.uuid) "
                   "and not exists (select 1 from v_pbx_ci_extension_people e where e.person_uuid=p.uuid) "
                   "and not exists (select 1 from v_pbx_ci_voice_variants v where v.person_uuid=p.uuid) "
                   "and not exists (select 1 from v_pbx_ci_voice_checks k where k.person_uuid=p.uuid) "
                   "and not exists (select 1 from v_pbx_ci_person_merges m where m.from_person=p.uuid or m.to_person=p.uuid) "
                   "and not exists (select 1 from v_pbx_ci_people c2 where c2.merged_into=p.uuid) returning p.uuid", (d,))


def _merge_dupes(conn, d):
    n = 0
    by = {}
    pmap = root_map(conn, d)
    for r in q(conn, "select uuid, name_norm from v_pbx_ci_people where domain_uuid=%s and merged_into is null order by insert_date", (d,)):
        by.setdefault(r["name_norm"], []).append(str(r["uuid"]))
    for nn, us in by.items():
        for u in us[1:]:
            try:
                merge_person(conn, d, u, us[0], "pbx-ci-worker", evidence={"reason": "same name", "name_norm": nn}, state="auto")
                n += 1
            except ValueError:
                pass
    return n


def seed(conn, domain_uuid=None, rebuild=False):
    stats = {}
    for d in _domains(conn, domain_uuid):
        if rebuild:
            q(conn, "delete from v_pbx_ci_extension_people where domain_uuid=%s and not confirmed and source<>'manual'", (d,))
            q(conn, "update v_pbx_ci_extension_people set calls=0, evidence='[]'::jsonb where domain_uuid=%s", (d,))
            q(conn, "update v_pbx_ci_calls set person_uuid=null, person_source=null, person_confidence=null "
                    "where domain_uuid=%s and person_source is distinct from 'manual'", (d,))
        base = ("select c.uuid from v_pbx_ci_calls c where c.domain_uuid=%s and c.status='done' and (c.person_source is null or c.person_source='extension_name') "
                "and exists (select 1 from v_pbx_ci_transcripts t where t.call_uuid=c.uuid) order by c.start_stamp")
        n1 = n2 = 0
        for r in q(conn, base, (d,)):                      # phase 1: strong evidence only, so extension rules see complete observations
            if resolve_call(conn, r["uuid"], strong_only=True):
                n1 += 1
        for r in q(conn, base, (d,)):                      # phase 2: extension-derived attribution for the rest
            if resolve_call(conn, r["uuid"]):
                n2 += 1
        dup = _merge_dupes(conn, d)
        orphans = len(_cleanup_orphans(conn, d)) if rebuild else 0
        stats[d] = {"strong": n1, "extension": n2, "dupes_merged": dup, "orphans_deleted": orphans}
        log.info("seed %s: %s", d, stats[d])
    return stats


# ---- CLI ----------------------------------------------------------------------------------------------------------
def show(conn, domain_uuid=None):
    for d in _domains(conn, domain_uuid):
        dn = (one(conn, "select domain_name from v_domains where domain_uuid=%s", (d,)) or {}).get("domain_name")
        print("== %s (%s)" % (dn, d))
        pmap = root_map(conn, d)
        names = {}
        for p in q(conn, "select p.uuid, p.name, p.confirmed, p.merged_into, "
                         "(select count(*) from v_pbx_ci_calls c where c.person_uuid=p.uuid) calls from v_pbx_ci_people p where p.domain_uuid=%s order by p.name", (d,)):
            names[str(p["uuid"])] = p["name"]
            ex = q(conn, "select extension, calls, source, confirmed from v_pbx_ci_extension_people where domain_uuid=%s and person_uuid=%s order by calls desc", (d, p["uuid"]))
            vs = q(conn, "select extension, samples, status from v_pbx_ci_voice_variants where domain_uuid=%s and person_uuid=%s order by extension", (d, p["uuid"]))
            print("%s%s %s calls=%s%s merged_into=%s" % ("  " if p["merged_into"] else "", str(p["uuid"])[:8], p["name"], p["calls"],
                                                         " [confirmed]" if p["confirmed"] else "", str(p["merged_into"])[:8] if p["merged_into"] else "-"))
            if ex:
                print("      ext: " + ", ".join("%s x%s %s%s" % (e["extension"], e["calls"], e["source"], "*" if e["confirmed"] else "") for e in ex))
            if vs:
                print("      var: " + ", ".join("%s n=%s %s" % (v["extension"], v["samples"], v["status"]) for v in vs))
        for m in q(conn, "select from_person, to_person, similarity, state from v_pbx_ci_person_merges where domain_uuid=%s order by created_at", (d,)):
            print("  merge %s -> %s sim=%s %s" % (names.get(str(m["from_person"]), str(m["from_person"])[:8]),
                                                  names.get(str(m["to_person"]), str(m["to_person"])[:8]), m["similarity"], m["state"]))


def _find(conn, s):
    s = str(s)
    rows = q(conn, "select uuid from v_pbx_ci_people where uuid::text like %s", (s + "%",))
    if len(rows) != 1:
        raise SystemExit("person %r: %d matches" % (s, len(rows)))
    return str(rows[0]["uuid"])


def main(argv=None):
    ap = argparse.ArgumentParser(description="agent identities")
    sp = ap.add_subparsers(dest="cmd", required=True)
    a1 = sp.add_parser("seed"); a1.add_argument("--domain"); a1.add_argument("--rebuild", action="store_true")
    a2 = sp.add_parser("show"); a2.add_argument("--domain")
    a3 = sp.add_parser("merge"); a3.add_argument("from_person"); a3.add_argument("to_person"); a3.add_argument("--actor", default="cli")
    a4 = sp.add_parser("split"); a4.add_argument("person"); a4.add_argument("--actor", default="cli")
    a = ap.parse_args(argv)
    logging.basicConfig(level=logging.INFO, format="%(message)s")
    import common
    conn = common.connect()
    if a.cmd == "seed":
        print(json.dumps(seed(conn, a.domain, a.rebuild), indent=1))
    elif a.cmd == "show":
        show(conn, a.domain)
    elif a.cmd == "merge":
        f, t = _find(conn, a.from_person), _find(conn, a.to_person)
        d = one(conn, "select domain_uuid from v_pbx_ci_people where uuid=%s", (f,))["domain_uuid"]
        print(merge_person(conn, d, f, t, a.actor))
    else:
        p = _find(conn, a.person)
        d = one(conn, "select domain_uuid from v_pbx_ci_people where uuid=%s", (p,))["domain_uuid"]
        split_person(conn, d, p, a.actor)
        print("split", p)


if __name__ == "__main__":
    main()
