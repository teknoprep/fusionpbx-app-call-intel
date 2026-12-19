"""Word / phrase usage scoring: deterministic, local, no AI and no audio. Per-domain rules (v_pbx_ci_word_rules) are matched against the
word list of the stored transcript; every (call, rule) gets one row in v_pbx_ci_word_results and one 'word:<rule uuid>' score item, so the
rules count in the call's total score like questionnaire questions (weighted mean of applicable items).
Worker use: apply_to_call() after scoring, process_pending() every cycle. Nothing here ever raises into the caller.
CLI:  wordscore.py [--domain UUID] [--workers 8] [--only uuid,uuid] [--limit N] [--all]"""
import argparse, json, os, sys, threading
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import common
from common import q, one, new_uuid, norm_text, log
import grading

MAX_GAP_S = 5.0
MAX_HITS = 20
SCOPES = ("agent", "customer", "both")


def _words(tr):
    w = (tr or {}).get("words") or []
    if isinstance(w, str):
        try:
            w = json.loads(w)
        except ValueError:
            w = []
    return [x for x in w if isinstance(x, dict)] if isinstance(w, list) else []


def _smap(tr):
    m = (tr or {}).get("speaker_map") or {}
    if isinstance(m, str):
        try:
            m = json.loads(m)
        except ValueError:
            m = {}
    return m if isinstance(m, dict) else {}


def _num(v, d=0.0):
    try:
        return float(v)
    except (TypeError, ValueError):
        return d


def word_roles(words, smap):
    """Per word: 'agent' / 'customer' / 'ivr' / None. Word role 'r' first, then the speaker label via speaker_map."""
    out = []
    for w in words:
        r = w.get("r") or (smap or {}).get(str(w.get("spk")))
        out.append(r if r in ("agent", "customer", "ivr") else None)
    return out


def fmt_t(t):
    t = int(max(0, t or 0))
    return "%d:%02d" % (t // 60, t % 60)


def phrase_tokens(phrases):
    """[(original phrase, [tokens])] - empty phrases dropped, duplicates (same tokens) dropped."""
    out, seen = [], set()
    for p in phrases or []:
        toks = norm_text(str(p)).split()
        if toks and tuple(toks) not in seen:
            seen.add(tuple(toks)); out.append((" ".join(str(p).split()), toks))
    return out


def find_hits(words, roles, scope, phrases, max_gap=MAX_GAP_S):
    """-> (hits, in_scope_words). A phrase matches consecutive normalised tokens of words in the scope, on consecutive word indices of
    one role (never across another speaker or an IVR / unlabelled word) with <= max_gap seconds between neighbouring words.
    hits: [{phrase, t, quote, role}] in time order (capped at MAX_HITS by the caller via hit_count)."""
    allowed = {"agent": ("agent",), "customer": ("customer",), "both": ("agent", "customer")}.get(scope, ("agent",))
    in_scope = sum(1 for r in roles if r in allowed)
    if not in_scope:
        return [], 0
    toks = []                       # (token, word index)
    for i, w in enumerate(words):
        if roles[i] in allowed:
            for t in norm_text(w.get("w", "")).split():
                toks.append((t, i))
    hits = []
    for phrase, pt in phrase_tokens(phrases):
        n = len(pt)
        for a in range(0, len(toks) - n + 1):
            if toks[a][0] != pt[0]:
                continue
            ok = True
            for k in range(n):
                if toks[a + k][0] != pt[k]:
                    ok = False; break
                if k:
                    i0, i1 = toks[a + k - 1][1], toks[a + k][1]
                    if i1 - i0 not in (0, 1) or roles[i0] != roles[i1]:
                        ok = False; break
                    if i1 != i0:
                        gap = _num(words[i1].get("s")) - _num(words[i0].get("e", words[i0].get("s")))
                        if gap > max_gap:
                            ok = False; break
            if not ok:
                continue
            i0, i1 = toks[a][1], toks[a + n - 1][1]
            lo, hi = max(0, i0 - 4), min(len(words), i1 + 5)
            quote = " ".join(str(words[j].get("w", "")).strip() for j in range(lo, hi) if roles[j] == roles[i0]).strip()
            hits.append({"phrase": phrase, "t": round(_num(words[i0].get("s")), 2), "quote": quote[:140], "role": roles[i0]})
    hits.sort(key=lambda h: (h["t"], h["phrase"]))
    return hits, in_scope


def points_for(used, used_points):
    up = max(0.0, min(100.0, _num(used_points)))
    return round(up if used else 100.0 - up, 1)


def evaluate_rule(rule, words, smap):
    """-> result dict {rule_uuid, applicable, used, hit_count, hits, points, weight, evidence, evidence_t}."""
    phrases = rule.get("phrases")
    if isinstance(phrases, str):
        try:
            phrases = json.loads(phrases)
        except ValueError:
            phrases = []
    scope = rule.get("scope") if rule.get("scope") in SCOPES else "agent"
    hits, in_scope = find_hits(words, word_roles(words, smap), scope, phrases if isinstance(phrases, list) else [])
    applicable = in_scope > 0
    used = bool(hits)
    pts = points_for(used, rule.get("used_points"))
    if not applicable:
        ev, evt = None, None
    elif used:
        ev, evt = 'Used "%s" at %s' % (hits[0]["phrase"], fmt_t(hits[0]["t"])), hits[0]["t"]
    else:
        ev, evt = "Not used", None
    return {"rule_uuid": str(rule["uuid"]), "applicable": applicable, "used": used, "hit_count": len(hits), "hits": hits[:MAX_HITS],
            "points": pts, "weight": _num(rule.get("weight"), 1.0), "evidence": ev, "evidence_t": evt}


def evaluate(rules, tr):
    words, smap = _words(tr), _smap(tr)
    return [evaluate_rule(r, words, smap) for r in rules]


def to_items(results):
    return [{"item_key": "word:" + r["rule_uuid"], "answer": 1 if r["used"] else 0, "points": r["points"] if r["applicable"] else None,
             "weight": r["weight"], "applicable": r["applicable"], "evidence": r["evidence"], "evidence_t": r["evidence_t"]} for r in results]


def load_rules(conn, domain_uuid):
    return q(conn, "select uuid, name, phrases, scope, used_points, weight, update_date from v_pbx_ci_word_rules "
                   "where domain_uuid=%s and enabled order by insert_date, uuid", (domain_uuid,))


def apply_to_call(conn, call, tr=None, rules=None):
    """Evaluate the domain's enabled rules for one call and store results + score items + the recomputed total. Never raises.
    -> {'rules': n, 'used': n, 'score': bool} or {'failed': True}"""
    try:
        if tr is None:
            tr = one(conn, "select words, speaker_map from v_pbx_ci_transcripts where call_uuid=%s order by insert_date desc limit 1", (call["uuid"],))
        if rules is None:
            rules = load_rules(conn, call["domain_uuid"])
        results = evaluate(rules, tr) if tr else [dict(evaluate_rule(r, [], {})) for r in rules]
        upd = {str(r["uuid"]): r.get("update_date") for r in rules}
        q(conn, "delete from v_pbx_ci_word_results where call_uuid=%s", (call["uuid"],))
        for r in results:
            q(conn, "insert into v_pbx_ci_word_results (uuid, domain_uuid, call_uuid, rule_uuid, used, hit_count, hits, points, weight, applicable, rule_update_date, insert_date, update_date)"
                    " values (%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,now(),now())",
              (new_uuid(), call["domain_uuid"], call["uuid"], r["rule_uuid"], r["used"], r["hit_count"], json.dumps(r["hits"]),
               r["points"], r["weight"], r["applicable"], upd.get(r["rule_uuid"])))
        sc = one(conn, "select uuid from v_pbx_ci_scores where call_uuid=%s order by insert_date desc limit 1", (call["uuid"],))
        if not sc:
            return {"rules": len(results), "used": sum(1 for r in results if r["used"]), "score": False}
        q(conn, "delete from v_pbx_ci_score_items where score_uuid=%s and item_key like 'word:%%'", (sc["uuid"],))
        for it in to_items(results):
            q(conn, "insert into v_pbx_ci_score_items (uuid, domain_uuid, score_uuid, call_uuid, item_key, answer, points, weight, applicable, evidence, evidence_t, insert_date)"
                    " values (%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,now())",
              (new_uuid(), call["domain_uuid"], sc["uuid"], call["uuid"], it["item_key"], it["answer"], it["points"], it["weight"],
               it["applicable"], it["evidence"], it["evidence_t"]))
        items = q(conn, "select points, weight, applicable from v_pbx_ci_score_items where score_uuid=%s", (sc["uuid"],))
        if items:
            total = grading.recompute(items)
            q(conn, "update v_pbx_ci_scores set total_score=%s, grade=%s, update_date=now() where uuid=%s", (total, grading.grade_for(total), sc["uuid"]))
        return {"rules": len(results), "used": sum(1 for r in results if r["used"]), "score": True}
    except Exception as e:             # noqa
        log.warning("wordscore failed call=%s: %s", str(call.get("uuid"))[:8], type(e).__name__)
        return {"failed": True}


PENDING_SQL = """select c.* from v_pbx_ci_calls c where c.status = 'done' and not c.internal
  and exists (select 1 from v_pbx_ci_scores s where s.call_uuid = c.uuid)
  and exists (select 1 from v_pbx_ci_transcripts t where t.call_uuid = c.uuid)
  and (exists (select 1 from v_pbx_ci_word_rules r where r.domain_uuid = c.domain_uuid and r.enabled and not exists
                (select 1 from v_pbx_ci_word_results w where w.call_uuid = c.uuid and w.rule_uuid = r.uuid and w.rule_update_date = r.update_date))
    or exists (select 1 from v_pbx_ci_word_results w left join v_pbx_ci_word_rules r on r.uuid = w.rule_uuid
                where w.call_uuid = c.uuid and (r.uuid is null or not r.enabled))
    or exists (select 1 from v_pbx_ci_score_items i where i.call_uuid = c.uuid and i.item_key like 'word:%%' and not exists
                (select 1 from v_pbx_ci_word_rules r where r.enabled and r.domain_uuid = c.domain_uuid and 'word:' || r.uuid::text = i.item_key)))
  {extra} order by c.start_stamp desc limit %s"""


def pending_calls(conn, limit=200, domain=None, only=None):
    extra, args = "", []
    if domain:
        extra += " and c.domain_uuid = %s"; args.append(domain)
    if only:
        extra += " and (c.uuid::text = any(%s) or c.xml_cdr_uuid::text = any(%s))"; args += [list(only), list(only)]
    return q(conn, PENDING_SQL.replace("{extra}", extra), args + [int(limit)])


def all_calls(conn, limit=None, domain=None, only=None):
    sql = ("select c.* from v_pbx_ci_calls c where c.status = 'done' and not c.internal and exists "
           "(select 1 from v_pbx_ci_scores s where s.call_uuid = c.uuid)")
    args = []
    if domain:
        sql += " and c.domain_uuid = %s"; args.append(domain)
    if only:
        sql += " and (c.uuid::text = any(%s) or c.xml_cdr_uuid::text = any(%s))"; args += [list(only), list(only)]
    sql += " order by c.start_stamp desc"
    if limit:
        sql += " limit %s"; args.append(int(limit))
    return q(conn, sql, args)


def process_pending(conn, limit=200):
    """Worker cycle: (re)evaluate done calls whose rule results are missing or out of date. -> [(call tag, 'wordscore', result)]"""
    out = []
    rules_cache = {}
    for call in pending_calls(conn, limit):
        d = call["domain_uuid"]
        if d not in rules_cache:
            rules_cache[d] = load_rules(conn, d)
        out.append((str(call["uuid"])[:8], "wordscore", apply_to_call(conn, call, rules=rules_cache[d])))
    return out


def run(calls, workers=8, connect=common.connect):
    from concurrent.futures import ThreadPoolExecutor
    stats = {"calls": len(calls), "done": 0, "failed": 0, "used": 0}
    lock, local, cache = threading.Lock(), threading.local(), {}

    def work(call):
        try:
            if getattr(local, "conn", None) is None or local.conn.closed:
                local.conn = connect()
            d = call["domain_uuid"]
            with lock:
                have = d in cache
            if not have:
                r = load_rules(local.conn, d)
                with lock:
                    cache[d] = r
            res = apply_to_call(local.conn, call, rules=cache[d])
        except Exception as e:         # noqa
            log.warning("wordscore call=%s: %s", str(call["uuid"])[:8], type(e).__name__)
            res = {"failed": True}
        with lock:
            if res.get("failed"):
                stats["failed"] += 1
            else:
                stats["done"] += 1; stats["used"] += res.get("used", 0)

    with ThreadPoolExecutor(max_workers=max(1, workers)) as ex:
        list(ex.map(work, calls))
    return stats


if __name__ == "__main__":
    import logging
    logging.basicConfig(level=logging.INFO, format="%(asctime)s %(levelname)s %(message)s")
    ap = argparse.ArgumentParser()
    ap.add_argument("--domain"); ap.add_argument("--workers", type=int, default=8); ap.add_argument("--only", default="")
    ap.add_argument("--limit", type=int); ap.add_argument("--all", action="store_true")
    a = ap.parse_args()
    conn = common.connect()
    only = [u for u in a.only.split(",") if u]
    calls = all_calls(conn, a.limit, a.domain, only) if a.all else pending_calls(conn, a.limit or 100000, a.domain, only)
    print(json.dumps(run(calls, a.workers)))
