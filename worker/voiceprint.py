"""Local agent voice profiles (no cloud), identity-based: one person owns voice variants (per extension and/or combined '*'); extensions are only
observations. The legacy per-extension table v_pbx_ci_voice_profiles is no longer used (left untouched). MFCC + deltas -> mean/std over voiced frames -> L2-normalised 52-dim vector.
The original recording is only ever opened read-only by ffmpeg. Stored as float32 little-endian bytes."""
import argparse, json, logging, os, subprocess, sys
import numpy as np
try:
    from scipy.fft import dct
except ImportError:
    from scipy.fftpack import dct
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from common import q, one, new_uuid, audit, log, channel_default, norm_text
import identity, agent_label

SR, FRAME, HOP, NFFT, NMEL, NCEP = 16000, 400, 160, 512, 26, 13   # 25 ms / 10 ms
ENROLL_MAX = 10
ENROLL_MIN_S = 60
DIMS = 4 * NCEP
# Population background (mean/std of the raw vectors over many agents), built by `voiceprint.py background`.
# Raw mean/std-MFCC vectors are all alike in direction (cosine ~0.97 between different people); subtracting the
# background and scaling per dimension is what makes the cosine discriminate. Without the file: plain L2.
BG_PATH = os.environ.get("PCI_VOICE_BG", os.path.join(os.path.dirname(os.path.abspath(__file__)), "voice_background.npz"))
_BG = {}
MERGE_SUGGEST_SIM = float(os.environ.get("PCI_VOICE_MERGE_SIM", "0.85"))
AUTO_MERGE_SIM = float(os.environ.get("PCI_VOICE_AUTO_MERGE_SIM", "0.93"))
SCAN_MAX = 60


def background():
    if "bg" not in _BG:
        try:
            z = np.load(BG_PATH)
            _BG["bg"] = (z["mu"].astype(np.float64), z["sd"].astype(np.float64))
        except Exception:                       # noqa  - missing file = no background
            _BG["bg"] = None
    return _BG["bg"]


def load_channel(path, channel, max_s=600):
    """Decode one channel of a stereo file to 16 kHz mono float32 (ffmpeg, read-only)."""
    ch = 1 if int(channel) == 1 else 0
    out = subprocess.run(["ffmpeg", "-v", "error", "-nostdin", "-i", path, "-vn", "-t", str(max_s),
                          "-af", "pan=mono|c0=c%d" % ch, "-ar", str(SR), "-f", "s16le", "-"],
                         capture_output=True, check=True).stdout
    return np.frombuffer(out, dtype="<i2").astype(np.float32) / 32768.0


def _mel(f): return 2595.0 * np.log10(1.0 + f / 700.0)
def _imel(m): return 700.0 * (10.0 ** (m / 2595.0) - 1.0)


def mel_bank(nmel=NMEL, nfft=NFFT, sr=SR, fmin=100.0, fmax=4000.0):
    pts = _imel(np.linspace(_mel(fmin), _mel(fmax), nmel + 2))
    bins = np.floor((nfft + 1) * pts / sr).astype(int)
    fb = np.zeros((nmel, nfft // 2 + 1))
    for m in range(1, nmel + 1):
        l, c, r = bins[m - 1], bins[m], bins[m + 1]
        for k in range(l, c):
            fb[m - 1, k] = (k - l) / max(1, c - l)
        for k in range(c, r):
            fb[m - 1, k] = (r - k) / max(1, r - c)
    return fb


_FB = mel_bank()
_WIN = np.hamming(FRAME)


def deltas(x, n=2):
    pad = np.pad(x, ((n, n), (0, 0)), mode="edge")
    den = 2 * sum(i * i for i in range(1, n + 1))
    return sum(i * (pad[n + i:len(x) + n + i] - pad[n - i:len(x) + n - i]) for i in range(1, n + 1)) / den


def voiceprint(sig, floor_db=-55.0, range_db=30.0, raw=False):
    """Return a L2-normalised float32 vector (DIMS,) (raw=True: the un-normalised mean/std vector), or None when there is too little voiced audio."""
    sig = np.asarray(sig, dtype=np.float64)
    if len(sig) < FRAME * 20:
        return None
    sig = np.append(sig[0], sig[1:] - 0.97 * sig[:-1])                  # pre-emphasis
    n = 1 + (len(sig) - FRAME) // HOP
    idx = np.arange(FRAME)[None, :] + HOP * np.arange(n)[:, None]
    fr = sig[idx] * _WIN
    edb = 10 * np.log10(np.mean(fr ** 2, axis=1) + 1e-12)
    spec = np.abs(np.fft.rfft(fr, NFFT)) ** 2 / NFFT
    ceps = dct(np.log(spec @ _FB.T + 1e-10), type=2, axis=1, norm="ortho")[:, 1:NCEP + 1]   # c1..c13 (c0 = level, dropped)
    feat = np.hstack([ceps, deltas(ceps)])
    voiced = edb > max(floor_db, edb.max() - range_db)
    if voiced.sum() < 300:                                              # < 3 s of speech
        return None
    f = feat[voiced]
    v = np.concatenate([f.mean(axis=0), f.std(axis=0)])
    if raw:
        return v
    bg = background()
    if bg is not None:
        v = (v - bg[0]) / bg[1]
    return (v / (np.linalg.norm(v) or 1.0)).astype(np.float32)


def to_bytes(v): return np.asarray(v, dtype="<f4").tobytes()
def from_bytes(b): return np.frombuffer(bytes(b), dtype="<f4").astype(np.float32)


def cosine(a, b):
    a, b = np.asarray(a, dtype=np.float64), np.asarray(b, dtype=np.float64)
    d = np.linalg.norm(a) * np.linalg.norm(b)
    return float(a @ b / d) if d else 0.0


def embed_call(path, channel):
    return voiceprint(load_channel(path, channel))


def agent_channel(conn, domain_uuid):
    r = one(conn, "select agent_channel from v_pbx_ci_settings where domain_uuid=%s", (domain_uuid,))
    return channel_default((r or {}).get("agent_channel"))


def _stereo_ok(c):
    return bool(c.get("source_path")) and os.path.isfile(c["source_path"])


def consensus(pairs):
    """The agent's channel is not the same side in every recording (observed on pbx3), and the other side is a different
    customer each time. Pick the voice that recurs across calls: the candidate with the best summed best-channel
    similarity to the other calls is the seed; each call then contributes the channel closest to the seed."""
    if len(pairs) < 2:
        return [p[0] for p in pairs]
    def score(i, k):
        return sum(max(float(pairs[i][k] @ pairs[j][m]) for m in (0, 1)) for j in range(len(pairs)) if j != i)
    _, i, k = max(((score(i, k), i, k) for i in range(len(pairs)) for k in (0, 1)), key=lambda t: t[0])
    seed = pairs[i][k]
    return [max(p, key=lambda v: float(v @ seed)) for p in pairs]

def _settings(conn, domain_uuid):
    return one(conn, "select * from v_pbx_ci_settings where domain_uuid=%s", (domain_uuid,)) or {}


def _need(conn, domain_uuid):
    return int(_settings(conn, domain_uuid).get("voice_min_samples") or 3)


def _tr_channel(conn, call_uuid):
    """Agent channel (0/1) of the call's latest transcript, or None when unknown."""
    r = one(conn, "select agent_channel from v_pbx_ci_transcripts where call_uuid=%s order by insert_date desc limit 1", (call_uuid,))
    v = (r or {}).get("agent_channel")
    return int(v) if v in (0, 1) else None


def _norm(v):
    v = np.asarray(v, dtype=np.float64)
    return (v / (np.linalg.norm(v) or 1.0)).astype(np.float32)


def _upsert_variant(conn, d, person, ext, emb, samples, status, detail):
    """Never overwrites a ready variant with a non-ready one."""
    q(conn, "insert into v_pbx_ci_voice_variants (uuid, domain_uuid, person_uuid, extension, embedding, samples, status, detail) "
            "values (%s,%s,%s,%s,%s,%s,%s,%s) on conflict (domain_uuid, person_uuid, extension) do update set "
            "embedding=excluded.embedding, samples=excluded.samples, status=excluded.status, detail=excluded.detail, update_date=now() "
            "where excluded.status='ready' or v_pbx_ci_voice_variants.status<>'ready'",
      (new_uuid(), d, person, ext, emb, samples, status, detail))


def enroll_person(conn, domain_uuid, person_uuid, actor="pbx-ci-worker"):
    """Build voice variants for a person (all merged-in identities included) from STRONG-identified stereo recordings. -> (status, samples)."""
    need = _need(conn, domain_uuid)
    pmap = identity.root_map(conn, domain_uuid)
    root = identity.root_of(pmap, person_uuid)
    group = identity.group_uuids(pmap, root)
    calls = q(conn, "select c.uuid, c.source_path, c.agent_extension, "
                    "(select t.agent_channel from v_pbx_ci_transcripts t where t.call_uuid=c.uuid order by t.insert_date desc limit 1) tch "
                    "from v_pbx_ci_calls c where c.domain_uuid=%s and c.status='done' and c.person_uuid = any(%s::uuid[]) "
                    "and c.person_source in ('ai_spoken','ai_context','spoken_known','manual') and coalesce(c.internal_override, c.internal, false)=false "
                    "and c.duration_s>=%s and c.source_channels=2 and c.agent_source in ('record_name','extension_uuid') and c.source_path is not null "
                    "order by c.start_stamp desc limit %s", (domain_uuid, group, ENROLL_MIN_S, SCAN_MAX))
    known, unknown = [], []                     # known: (ext, vec); unknown: (ext, [v0, v1])
    for c in calls:
        if len(known) + len(unknown) >= ENROLL_MAX:
            break
        if not _stereo_ok(c):
            continue
        ext = c["agent_extension"] or "?"
        try:
            if c["tch"] in (0, 1):
                v = voiceprint(load_channel(c["source_path"], int(c["tch"])))
                if v is not None:
                    known.append((ext, v))
            else:
                p = [voiceprint(load_channel(c["source_path"], k)) for k in (0, 1)]
                if p[0] is not None and p[1] is not None:
                    unknown.append((ext, p))
        except Exception as e:                  # noqa
            log.warning("voiceprint failed for %s: %s", str(c["uuid"])[:8], type(e).__name__)
    usable = list(known)
    if unknown:
        if known:
            seed = _norm(np.mean([v for _, v in known], axis=0))
            usable += [(e, max(p, key=lambda v: float(v @ seed))) for e, p in unknown]
        elif len(unknown) >= 2:
            usable += list(zip([e for e, _ in unknown], consensus([p for _, p in unknown])))
    total = len(usable)
    by = {}
    for e, v in usable:
        by.setdefault(e, []).append(v)
    built = 0
    for e, vs in by.items():
        if e != "?" and len(vs) >= need:
            _upsert_variant(conn, domain_uuid, root, e, to_bytes(_norm(np.mean(vs, axis=0))), len(vs), "ready", None)
            built += 1
    if total >= need:
        _upsert_variant(conn, domain_uuid, root, "*", to_bytes(_norm(np.mean([v for _, v in usable], axis=0))), total, "ready", None)
        status = "ready"
    else:
        detail = "%d usable calls, need %d" % (total, need)
        _upsert_variant(conn, domain_uuid, root, "*", None, total, "insufficient", detail)
        status = "ready" if built else "insufficient"
    # nothing may stay 'requested' (also on merged-in identities)
    q(conn, "update v_pbx_ci_voice_variants set status='insufficient', detail=%s, samples=%s, update_date=now() "
            "where domain_uuid=%s and person_uuid = any(%s::uuid[]) and status='requested'",
      ("%d usable calls, need %d" % (total, need), total, domain_uuid, group))
    audit(conn, domain_uuid, "voice_profile_build", root, {"samples": total, "status": status, "extension_variants": built}, actor=actor)
    return status, total


def process_requests(conn):
    """Profiles requested in the web UI (www-data cannot run ffmpeg on the originals): people flagged + variants left 'requested'."""
    out = []
    for s in q(conn, "select domain_uuid from v_pbx_ci_settings where enabled"):
        d = s["domain_uuid"]
        todo = {}
        for r in q(conn, "select uuid from v_pbx_ci_people where domain_uuid=%s and profile_requested_at is not null", (d,)):
            todo[str(r["uuid"])] = True
        for r in q(conn, "select distinct person_uuid from v_pbx_ci_voice_variants where domain_uuid=%s and status='requested'", (d,)):
            todo[str(r["person_uuid"])] = True
        for p in todo:
            try:
                out.append((p,) + enroll_person(conn, d, p))
            except Exception as e:              # noqa
                log.warning("voice enroll %s failed: %s", p[:8], type(e).__name__)
                q(conn, "update v_pbx_ci_voice_variants set status='error', detail=%s, update_date=now() where domain_uuid=%s and person_uuid=%s and status='requested'",
                  (type(e).__name__, d, p))
            q(conn, "update v_pbx_ci_people set profile_requested_at=null where uuid=%s and domain_uuid=%s", (p, d))
    return out


def enroll_all(conn, domain_uuid=None):
    """Build/refresh profiles for every active person that has at least one strongly attributed call. -> [(name, status, samples)]."""
    out = []
    for s in q(conn, "select domain_uuid from v_pbx_ci_settings where enabled"):
        d = s["domain_uuid"]
        if domain_uuid and str(d) != str(domain_uuid):
            continue
        pmap = identity.root_map(conn, d)
        roots = {identity.root_of(pmap, r["person_uuid"]) for r in q(
            conn, "select distinct person_uuid from v_pbx_ci_calls where domain_uuid=%s and person_uuid is not null and status='done' "
                  "and person_source in ('ai_spoken','ai_context','spoken_known','manual')", (d,))}
        for root in sorted(roots):
            nm = (one(conn, "select name from v_pbx_ci_people where uuid=%s", (root,)) or {}).get("name")
            try:
                out.append((nm,) + enroll_person(conn, d, root, actor="cli"))
            except Exception as e:              # noqa
                log.warning("enroll %s failed: %s", nm, type(e).__name__)
                out.append((nm, "error", 0))
    return out


def _own_extension(conn, call, root, person_name, variant_ext):
    """The person's own extension (manual link first, then matching extension name); never the call's own extension."""
    r = one(conn, "select extension from v_pbx_ci_extension_people where domain_uuid=%s and person_uuid=%s and source='manual' "
                  "order by update_date desc limit 1", (call["domain_uuid"], root))
    if r and (r.get("extension") or "").strip():
        return str(r["extension"]).strip()
    if variant_ext and variant_ext != "*":
        return variant_ext
    try:
        return agent_label.person_extension(conn, call, person_name)
    except Exception:                       # noqa
        return None


def _name_known(conn, domain_uuid, name):
    """True when a spoken agent name matches a known person/alias or a staff extension name (full name or first name)."""
    n = " ".join(str(name or "").split()).strip()
    if not n:
        return False
    low = n.lower()
    first = low.split()[0]
    for r in q(conn, "select name, aliases from v_pbx_ci_people where domain_uuid=%s and merged_into is null", (domain_uuid,)):
        pn = " ".join(str(r["name"] or "").split()).lower()
        if pn == low or pn.split()[0] == first:
            return True
        for a in identity._aliases(r.get("aliases")):
            if " ".join(str(a).split()).lower() == low:
                return True
    for r in q(conn, "select effective_caller_id_name n from v_extensions where domain_uuid=%s", (domain_uuid,)):
        en = " ".join(str(r["n"] or "").split()).lower()
        if en and (en == low or en.split()[0] == first):
            return True
    return False


def _extension_person_root(conn, c, pmap, root):
    """The extension's caller-id person root when it is the same person as the voice candidate root, else None."""
    import agent_label
    en = " ".join(str(agent_label.ext_name(conn, c) or "").split())
    if not en:
        return None
    rows = q(conn, "select uuid, name from v_pbx_ci_people where domain_uuid=%s and merged_into is null", (c["domain_uuid"],))
    for r in rows:
        if str(r["name"] or "").strip().lower() == en.lower():
            if identity.root_of(pmap, r["uuid"]) == root:
                return root
    return None


def _apply_extension_person(conn, c, root, sim, variant_ext, old_name):
    """Unknown spoken name + known extension person + voice candidate same person: attribute the call to that person.
    Keeps the agent channel / roles; source ai_extension (0.8); never overrides manual or an existing voice match."""
    tr = one(conn, "select * from v_pbx_ci_transcripts where call_uuid=%s order by insert_date desc limit 1", (c["uuid"],))
    if not tr or c.get("person_source") == "manual" or tr.get("agent_person_source") in ("manual", "voice_match"):
        return False
    person = one(conn, "select uuid, name from v_pbx_ci_people where uuid=%s", (root,))
    if not person or not person.get("name"):
        return False
    pname = str(person["name"]).strip()
    if not pname or pname.lower() == str(old_name or "").strip().lower():
        return False
    ext = _own_extension(conn, c, root, pname, variant_ext)
    ev = "extension %s is %s; voice profile best candidate %.2f; spoken name \"%s\" is not a known person" % (
        c.get("agent_extension") or "?", pname, sim, str(old_name or "").strip())
    q(conn, "update v_pbx_ci_transcripts set agent_person=%s, agent_person_source='ai_extension', agent_person_confidence=0.8, "
            "agent_person_evidence=cast(%s as jsonb), agent_person_extension=%s, update_date=now() where uuid=%s",
      (pname, json.dumps([ev]), ext, tr["uuid"]))
    old_low = str(old_name or "").strip().lower()
    if old_low:
        q(conn, "update v_pbx_ci_call_speakers set display_name=%s, name_source='extension', confidence=0.8, evidence=%s, "
                "update_date=now() where call_uuid=%s and lower(btrim(coalesce(display_name,''))) = %s and display_name <> %s",
          (pname, ev, c["uuid"], old_low, pname))
    q(conn, "update v_pbx_ci_calls set person_uuid=%s, person_source='ai_extension', person_confidence=0.8, update_date=now() where uuid=%s",
      (root, c["uuid"]))
    audit(conn, c["domain_uuid"], "voice_extension_fallback", c["uuid"],
          {"person": pname, "person_uuid": root, "similarity": sim, "from_person": old_name,
           "extension": c.get("agent_extension"), "variant_extension": variant_ext}, actor="pbx-ci-worker")
    return True


def apply_match(conn, c, root, sim, channel, variant_ext):
    """A voice-profile match is authoritative for the agent person: update the call, the transcript, the speaker roster
    and (when the matched voice lies on the other channel) the call's agent channel and word/speaker roles. Never touches v_extensions.
    Respects a manual attribution. Returns True when anything changed."""
    d = c["domain_uuid"]
    tr = one(conn, "select * from v_pbx_ci_transcripts where call_uuid=%s order by insert_date desc limit 1", (c["uuid"],))
    if not tr:
        return False
    person = one(conn, "select uuid, name from v_pbx_ci_people where uuid=%s", (root,))
    if not person or not person.get("name"):
        return False
    pname = str(person["name"]).strip()
    if c.get("person_source") == "manual":
        return False
    old_name = str(tr.get("agent_person") or "").strip()
    old_spoken = str(tr.get("agent_spoken_name") or "").strip()
    old_call_name = ""
    if c.get("person_uuid"):
        op = one(conn, "select name from v_pbx_ci_people where uuid=%s", (c["person_uuid"],))
        old_call_name = str((op or {}).get("name") or "").strip()
    changed = False
    ext = _own_extension(conn, c, root, pname, variant_ext)
    # Correct the per-call agent channel when the matched voice is on the other side, so roles/sides agree with the identity.
    if channel in (0, 1) and int(tr.get("agent_channel") if tr.get("agent_channel") is not None else -1) != channel \
            and tr.get("agent_channel_source") != "manual":
        try:
            words = tr.get("words") or []
            if isinstance(words, str):
                words = json.loads(words)
            if isinstance(words, list) and words:
                for w in words:
                    if not isinstance(w, dict) or w.get("r") == "ivr":
                        continue
                    wc = w.get("c")
                    if wc in (0, 1):
                        w["r"] = "agent" if wc == channel else "customer"
                cnt = {}
                for w in words:
                    if isinstance(w, dict) and w.get("spk") is not None and w.get("r") in ("agent", "customer", "ivr"):
                        cnt.setdefault(str(w["spk"]), {}).setdefault(w["r"], 0)
                        cnt[str(w["spk"])][w["r"]] += 1
                smap = {k: max(v.items(), key=lambda kv: kv[1])[0] for k, v in cnt.items()}
                q(conn, "update v_pbx_ci_transcripts set words=cast(%s as jsonb), speaker_map=cast(%s as jsonb), agent_channel=%s, "
                        "agent_channel_source='voice_match', speaker_map_note=%s, update_date=now() where uuid=%s",
                  (json.dumps(words), json.dumps(smap), channel, "roles per word from voice match channel", tr["uuid"]))
                for k, side in smap.items():
                    q(conn, "update v_pbx_ci_call_speakers set side=%s, update_date=now() where call_uuid=%s and speaker_key=%s",
                      (side, c["uuid"], k))
                changed = True
        except Exception as e:              # noqa
            log.warning("voice channel update failed call=%s: %s", str(c["uuid"])[:8], type(e).__name__)
    ev = "voice profile match %.2f" % sim
    q(conn, "update v_pbx_ci_transcripts set agent_person=%s, agent_person_source='voice_match', agent_person_confidence=%s, "
            "agent_person_evidence=cast(%s as jsonb), agent_person_extension=%s, update_date=now() where uuid=%s",
      (pname, sim, json.dumps([ev]), ext, tr["uuid"]))
    names = {n.lower() for n in (old_name, old_spoken, old_call_name) if n}
    for n in names:
        rows = q(conn, "update v_pbx_ci_call_speakers set display_name=%s, name_source='voice_profile', confidence=%s, evidence=%s, "
                       "update_date=now() where call_uuid=%s and lower(btrim(coalesce(display_name,''))) = %s and display_name <> %s returning speaker_key",
                 (pname, sim, ev, c["uuid"], n, pname))
        if rows:
            changed = True
    q(conn, "update v_pbx_ci_calls set person_uuid=%s, person_source='voice_match', person_confidence=%s, update_date=now() where uuid=%s",
      (root, sim, c["uuid"]))
    if old_name != pname or c.get("person_source") != "voice_match" or str(c.get("person_uuid")) != str(root):
        changed = True
    if changed:
        try:
            audit(conn, d, "voice_match_update", c["uuid"],
                  {"person": pname, "person_uuid": root, "similarity": sim, "from_person": old_name, "channel": channel}, actor="pbx-ci-worker")
        except Exception:                  # noqa
            pass
    return changed


def _extension_owner_root(conn, c, pmap):
    """Root person of the call's own extension: established extension person first, then an exact caller-id name in the roster."""
    ext = (c.get("agent_extension") or "").strip()
    if not ext:
        return None
    try:
        root = identity._ext_person(conn, c["domain_uuid"], ext, pmap)
        if root:
            return root
    except Exception:                        # noqa
        pass
    try:
        en = " ".join(str(agent_label.ext_name(conn, c) or "").split())
        if en:
            r = one(conn, "select uuid from v_pbx_ci_people where domain_uuid=%s and merged_into is null "
                          "and lower(btrim(name))=lower(btrim(%s)) limit 1", (c["domain_uuid"], en))
            if r:
                return identity.root_of(pmap, r["uuid"])
    except Exception:                        # noqa
        pass
    return None


def extension_channel(conn, call):
    """Stereo channel (0/1) clearly carrying the extension owner's voice profile, else None.
    Compares both sides of the recording with that person's ready variants (all merged identities); needs a real match
    (>= EXT_CHANNEL_MIN) and a clear gap over the other side (>= EXT_CHANNEL_GAP) so a stale profile cannot flip a call."""
    if int(call.get("source_channels") or 0) != 2 or not _stereo_ok(call):
        return None
    d = call["domain_uuid"]
    pmap = identity.root_map(conn, d)
    root = _extension_owner_root(conn, call, pmap)
    if not root:
        return None
    group = identity.group_uuids(pmap, root)
    rows = q(conn, "select embedding from v_pbx_ci_voice_variants where domain_uuid=%s and person_uuid = any(%s::uuid[]) "
                   "and status='ready' and embedding is not null", (d, group))
    embs = [from_bytes(r["embedding"]) for r in rows]
    if not embs:
        return None
    sims = []
    for ch in (0, 1):
        v = embed_call(call["source_path"], ch)
        if v is None:
            return None
        sims.append(max(cosine(v, e) for e in embs))
    best = 0 if sims[0] >= sims[1] else 1
    sim, other = sims[best], sims[1 - best]
    if sim >= 0.45 and sim - other >= 0.2:
        return best, round(sim, 4), str(root)
    return None


def check(conn, call_uuid, force=False):
    """Compare the call audio (both stereo sides, the transcript's agent channel first) with every ready person voice profile in the domain.
    Stores the best candidate in v_pbx_ci_voice_checks. When the match passes the domain threshold the person attribution, transcript and
    speaker roster are updated (voice_match). Returns (sim, matched) or None."""
    c = one(conn, "select c.*, s.voice_match_threshold thr, s.agent_channel s_agent_channel from v_pbx_ci_calls c join v_pbx_ci_settings s using(domain_uuid) where c.uuid=%s", (call_uuid,))
    if not c or int(c["source_channels"] or 0) != 2 or not _stereo_ok(c):
        return None
    d = c["domain_uuid"]
    pmap = identity.root_map(conn, d)
    rows = q(conn, "select v.uuid, v.person_uuid, v.extension, v.embedding from v_pbx_ci_voice_variants v "
                   "where v.domain_uuid=%s and v.status='ready' and v.embedding is not null", (d,))
    vars_ = []
    for r in rows:
        root = identity.root_of(pmap, r["person_uuid"])
        if root:
            vars_.append((root, r["uuid"], r["extension"], r["embedding"]))
    if not vars_:
        return None
    tch = _tr_channel(conn, call_uuid)
    first = tch if tch in (0, 1) else channel_default(c.get("s_agent_channel"))
    order = [first] + [k for k in (0, 1) if k != first]
    thr = float(c["thr"] or 0.8)
    best = None
    for ch in order:
        v = embed_call(c["source_path"], ch)
        if v is None:
            continue
        for root, vu, vext, emb in vars_:
            s = cosine(v, from_bytes(emb))
            if best is None or s > best[0]:
                best = (s, root, vu, vext, ch)
        if best is not None and best[0] >= thr:
            break                           # a clear match on the likely agent side is enough
    if best is None:
        return None
    sim = round(best[0], 4)
    matched = sim >= thr
    q(conn, "insert into v_pbx_ci_voice_checks (uuid, domain_uuid, call_uuid, extension, similarity, matched, person_uuid, variant_uuid) "
            "values (%s,%s,%s,%s,%s,%s,%s,%s) on conflict (call_uuid) do update set similarity=excluded.similarity, matched=excluded.matched, "
            "extension=excluded.extension, person_uuid=excluded.person_uuid, variant_uuid=excluded.variant_uuid, created_at=now()",
      (new_uuid(), d, call_uuid, c["agent_extension"], sim, matched, best[1], best[2]))
    if matched:
        try:
            apply_match(conn, c, best[1], sim, best[4], best[3])
        except Exception as e:              # noqa
            log.warning("voice match update failed call=%s: %s", str(call_uuid)[:8], type(e).__name__)
    elif sim >= 0.5:
        # Unknown transcribed name on a known extension whose voice candidate is the same person (e.g. a name the ASR misheard).
        try:
            tr = one(conn, "select agent_person, agent_person_source from v_pbx_ci_transcripts where call_uuid=%s order by insert_date desc limit 1", (call_uuid,))
            old_name = str((tr or {}).get("agent_person") or "").strip()
            if old_name and tr.get("agent_person_source") not in ("manual", "voice_match", "ai_extension") \
                    and not _name_known(conn, d, old_name) and _extension_person_root(conn, c, pmap, best[1]):
                _apply_extension_person(conn, c, best[1], sim, best[3], old_name)
        except Exception as e:              # noqa
            log.warning("voice extension fallback failed call=%s: %s", str(call_uuid)[:8], type(e).__name__)
    return sim, matched


def after_done(conn, call_uuid):
    """Worker hook: never raises, does nothing while the feature is off."""
    try:
        r = one(conn, "select s.voice_profiles_enabled e from v_pbx_ci_calls c join v_pbx_ci_settings s using(domain_uuid) where c.uuid=%s", (call_uuid,))
        if r and r["e"]:
            check(conn, call_uuid)
    except Exception as e:                      # noqa
        log.warning("voice check failed for %s: %s", str(call_uuid)[:8], type(e).__name__)


def suggest_merges(conn, domain_uuid=None):
    """Compare people by voice. Very similar voices with compatible names merge automatically (reversible); others are suggested.
    Pairs a human dismissed or split are never suggested again. -> {'auto': n, 'suggested': n}"""
    res = {"auto": 0, "suggested": 0}
    need_default = 3
    for s in q(conn, "select domain_uuid, voice_min_samples from v_pbx_ci_settings where enabled and voice_profiles_enabled"):
        d = s["domain_uuid"]
        if domain_uuid and str(d) != str(domain_uuid):
            continue
        need = int(s["voice_min_samples"] or need_default)
        pmap = identity.root_map(conn, d)
        people = {}
        for r in q(conn, "select v.person_uuid, v.extension, v.samples, v.embedding from v_pbx_ci_voice_variants v "
                         "where v.domain_uuid=%s and v.status='ready' and v.embedding is not null", (d,)):
            root = identity.root_of(pmap, r["person_uuid"])
            p = people.setdefault(root, {"embs": [], "samples": 0, "exts": set()})
            p["embs"].append(from_bytes(r["embedding"]))
            p["samples"] = max(p["samples"], int(r["samples"] or 0))
            p["exts"].add(r["extension"])
        info = {str(r["uuid"]): r for r in q(conn, "select uuid, name, confirmed, merged_into from v_pbx_ci_people where domain_uuid=%s", (d,))}
        roots = sorted(r for r in people if r in info and not info[r]["merged_into"])
        for i, a in enumerate(roots):
            for b in roots[i + 1:]:
                sim = max(cosine(x, y) for x in people[a]["embs"] for y in people[b]["embs"])
                if sim < MERGE_SUGGEST_SIM:
                    continue
                ex = one(conn, "select state from v_pbx_ci_person_merges where domain_uuid=%s and ((from_person=%s and to_person=%s) or (from_person=%s and to_person=%s)) "
                               "order by (state='dismissed' or state='split') desc limit 1", (d, a, b, b, a))
                if ex and ex["state"] != "suggested":
                    continue                    # dismissed / split / accepted / auto: never re-suggest
                # the person with more evidence (confirmed, then more samples) is kept as the target
                ka = (bool(info[a]["confirmed"]), people[a]["samples"], a)
                kb = (bool(info[b]["confirmed"]), people[b]["samples"], b)
                to, fr = (a, b) if ka >= kb else (b, a)
                na, nb = info[fr]["name"], info[to]["name"]
                compat = norm_text(na) == norm_text(nb) or \
                    agent_label.match(agent_label._first(na), agent_label._first(nb)) == "exact" or \
                    agent_label.match(agent_label._first(nb), agent_label._first(na)) == "exact"
                evd = {"similarity": round(sim, 4), "names": [na, nb], "names_compatible": bool(compat),
                       "samples_a": people[fr]["samples"], "samples_b": people[to]["samples"],
                       "extensions": sorted(people[fr]["exts"] | people[to]["exts"])}
                if sim >= AUTO_MERGE_SIM and compat and min(people[a]["samples"], people[b]["samples"]) >= need:
                    identity.merge_person(conn, d, fr, to, "pbx-ci-worker", similarity=round(sim, 4), evidence=evd, state="auto")
                    res["auto"] += 1
                    continue
                if ex:                          # existing 'suggested' row: refresh similarity/evidence (in whichever direction it exists)
                    q(conn, "update v_pbx_ci_person_merges set similarity=%s, evidence=cast(%s as jsonb) where domain_uuid=%s and state='suggested' "
                            "and ((from_person=%s and to_person=%s) or (from_person=%s and to_person=%s))",
                      (round(sim, 4), json.dumps(evd), d, a, b, b, a))
                else:
                    q(conn, "insert into v_pbx_ci_person_merges (uuid, domain_uuid, from_person, to_person, similarity, evidence, state) "
                            "values (%s,%s,%s,%s,%s,cast(%s as jsonb),'suggested') on conflict (domain_uuid, from_person, to_person) do nothing",
                      (new_uuid(), d, fr, to, round(sim, 4), json.dumps(evd)))
                    res["suggested"] += 1
    return res


def build_background(conn, per_ext=6):
    """Mean/std of raw vectors from stereo agent calls of every extension (read-only on the originals)."""
    vecs = []
    for e in q(conn, "select distinct domain_uuid, agent_extension from v_pbx_ci_calls where agent_extension is not null and source_channels=2"):
        ch = agent_channel(conn, e["domain_uuid"])
        n = 0
        for c in q(conn, "select source_path from v_pbx_ci_calls where domain_uuid=%s and agent_extension=%s and status='done' and agent_source='record_name' "
                         "and source_channels=2 and duration_s>=%s and coalesce(internal_override, internal, false)=false and source_path is not null "
                         "order by start_stamp desc limit 20", (e["domain_uuid"], e["agent_extension"], ENROLL_MIN_S)):
            if n >= per_ext:
                break
            try:
                if _stereo_ok(c):
                    v = voiceprint(load_channel(c["source_path"], ch), raw=True)
                    if v is not None:
                        vecs.append(v); n += 1
            except Exception as ex:             # noqa
                log.warning("background: %s", type(ex).__name__)
    if len(vecs) < 10:
        raise RuntimeError("only %d samples for the background" % len(vecs))
    a = np.array(vecs)
    np.savez(BG_PATH, mu=a.mean(axis=0), sd=np.maximum(a.std(axis=0), 1e-3))
    _BG.clear()
    return len(vecs)


def _find_person(conn, s):
    s = str(s)
    rows = q(conn, "select uuid from v_pbx_ci_people where merged_into is null and (uuid::text like %s or name_norm like %s)", (s + "%", "%" + norm_text(s) + "%"))
    if len(rows) != 1:
        raise SystemExit("person %r: %d matches" % (s, len(rows)))
    return str(rows[0]["uuid"])


def main():
    ap = argparse.ArgumentParser(description="agent voice profiles (per person)")
    sp = ap.add_subparsers(dest="cmd", required=True)
    sp.add_parser("enroll-person").add_argument("person")
    sp.add_parser("enroll-all")
    sp.add_parser("check").add_argument("call_uuid")
    sp.add_parser("check-all")
    sp.add_parser("suggest")
    sp.add_parser("background")
    m = sp.add_parser("merge"); m.add_argument("from_person"); m.add_argument("to_person")
    sp.add_parser("split").add_argument("person")
    sp.add_parser("show")
    a = ap.parse_args()
    logging.basicConfig(level=logging.INFO, format="%(message)s")
    import common
    conn = common.connect()
    if a.cmd == "enroll-person":
        p = _find_person(conn, a.person)
        d = one(conn, "select domain_uuid from v_pbx_ci_people where uuid=%s", (p,))["domain_uuid"]
        print(p[:8], *enroll_person(conn, d, p, actor="cli"))
    elif a.cmd == "enroll-all":
        res = enroll_all(conn)
        for r in res:
            print(*r)
        print("people:", len(res), "ready:", sum(1 for r in res if r[1] == "ready"))
    elif a.cmd == "suggest":
        print(suggest_merges(conn))
    elif a.cmd == "background":
        print("background built from", build_background(conn), "calls ->", BG_PATH)
    elif a.cmd == "check":
        print(check(conn, a.call_uuid))
    elif a.cmd == "merge":
        sys.argv = ["identity.py", "merge", a.from_person, a.to_person]; identity.main()
    elif a.cmd == "split":
        sys.argv = ["identity.py", "split", a.person]; identity.main()
    elif a.cmd == "show":
        identity.show(conn)
    else:
        for c in q(conn, "select c.uuid from v_pbx_ci_calls c where c.status='done' and c.source_channels=2 and coalesce(c.internal,false)=false order by c.start_stamp desc"):
            try:
                print(str(c["uuid"])[:8], check(conn, c["uuid"]), flush=True)
            except Exception as e:              # noqa
                print(str(c["uuid"])[:8], "error", type(e).__name__)


if __name__ == "__main__":
    main()
