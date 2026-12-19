"""Find new recordings in v_xml_cdr (read only) and queue one job per recording."""
import os, re, time, datetime
from common import q, one, new_uuid, log
import classify


def stable(path, wait=2.0):
    try:
        a = os.stat(path)
        if time.time() - a.st_mtime < 20:      # still being written
            return False
        time.sleep(wait)
        b = os.stat(path)
        return a.st_size == b.st_size and b.st_size > 0
    except OSError:
        return False


def agent_from_record(conn, domain_uuid, record_name, fallback_uuid, fallback_ext):
    """-> (extension_uuid, extension, source). Extension comes from ';ext=NNN' in the recording name (same domain)."""
    m = re.search(r";ext=(\d+)", record_name or "")
    if m:
        e = one(conn, "select extension_uuid, extension from v_extensions where domain_uuid=%s and extension=%s", (domain_uuid, m.group(1)))
        if e:
            return e["extension_uuid"], e["extension"], "record_name"
    return fallback_uuid, fallback_ext, "extension_uuid"


REC_ROOT = "/usr/local/freeswitch/recordings"
MONTHS = ["Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"]


def find_inbound_recording(domain_name, bridge_uuid, start_stamp, root=None):
    """Path of the inbound recording for an A-leg uuid, or None. Tries start date and +/- 1 day."""
    base = os.path.join(root or REC_ROOT, domain_name, "archive")
    if not os.path.isdir(base) or not start_stamp:
        return None
    tag = "guid_" + str(bridge_uuid).lower()
    for off in (0, -1, 1):
        d = start_stamp + datetime.timedelta(days=off)
        folder = os.path.join(base, "%04d" % d.year, MONTHS[d.month - 1], "%02d" % d.day)
        if not os.path.isdir(folder):
            continue
        for f in sorted(os.listdir(folder)):
            if "_INBOUND_" in f and tag in f.lower() and f.endswith(".mp3"):
                return os.path.join(folder, f)
    return None


def discover(conn, only=None, limit=25, do_stable_wait=True):
    """only: optional list of xml_cdr uuids (test selection; bypasses the watermark but not the other rules)."""
    queued = []
    for s in q(conn, "select s.*, d.domain_name from v_pbx_ci_settings s join v_domains d using(domain_uuid) where s.enabled"):
        sql = ("select x.xml_cdr_uuid, x.record_path, x.record_name, x.billsec, x.start_stamp, x.direction, x.extension_uuid, e.extension, x.caller_id_number, x.destination_number, ((x.direction <> 'inbound' and e.extension is not null or exists (select 1 from v_extensions a where a.domain_uuid = x.domain_uuid and a.extension = x.caller_id_number)) and exists (select 1 from v_extensions b where b.domain_uuid = x.domain_uuid and b.extension = x.destination_number)) as internal "
               "from v_xml_cdr x left join v_extensions e on e.extension_uuid = x.extension_uuid "
               "where x.domain_uuid = %s and x.record_name is not null and x.record_name <> '' and x.billsec >= %s "
               "and not exists (select 1 from v_pbx_ci_calls c where c.xml_cdr_uuid = x.xml_cdr_uuid) ")
        args = [s["domain_uuid"], max(60, int(s["min_duration_s"] or 60))]  # hard floor: never discover calls under 60 s
        if only:
            sql += "and x.xml_cdr_uuid = any(%s::uuid[]) "
            args.append(list(only))
        else:
            if not s["watermark"]:
                continue
            sql += "and x.start_stamp > %s "
            args.append(s["watermark"])
        sql += "order by x.start_stamp limit %s"
        args.append(limit)
        nums = classify.number_set(s.get("internal_numbers"))
        for r in q(conn, sql, args):
            r["internal"] = bool(r["internal"]) or classify.number_match(nums, r["caller_id_number"], r["destination_number"])
            path = os.path.join(r["record_path"], r["record_name"])
            if not os.path.isfile(path):
                log.info("skip %s: file missing", str(r["xml_cdr_uuid"])[:8]); continue
            if do_stable_wait and not stable(path):
                log.info("skip %s: not stable yet", str(r["xml_cdr_uuid"])[:8]); continue
            if one(conn, "select 1 as x from v_pbx_ci_calls where xml_cdr_uuid = %s", (r["xml_cdr_uuid"],)):
                continue
            cu = new_uuid()
            a_uuid, a_ext, a_src = agent_from_record(conn, s["domain_uuid"], r["record_name"], r["extension_uuid"], r["extension"])
            q(conn, "insert into v_pbx_ci_calls (uuid, domain_uuid, xml_cdr_uuid, status, source_path, source_size, duration_s, "
                    "agent_extension_uuid, agent_extension, agent_source, direction, start_stamp, internal, insert_date, update_date) values (%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,now(),now())",
              (cu, s["domain_uuid"], r["xml_cdr_uuid"], 'internal' if r["internal"] else 'queued', path, os.stat(path).st_size, r["billsec"],
               a_uuid, a_ext, a_src, r["direction"], r["start_stamp"], bool(r["internal"])))
            queued.append(str(r["xml_cdr_uuid"]))
        # inbound B-leg rows: no record_name; the recording is named after the A-leg uuid (bridge_uuid)
        if not os.path.isdir(os.path.join(REC_ROOT, s["domain_name"])):
            continue
        sql = ("select x.xml_cdr_uuid, x.bridge_uuid, x.billsec, x.start_stamp, x.extension_uuid, e.extension, x.caller_id_number, x.destination_number, "
               "(exists (select 1 from v_extensions a where a.domain_uuid = x.domain_uuid and a.extension = x.caller_id_number) and e.extension is not null) as internal "
               "from v_xml_cdr x left join v_extensions e on e.extension_uuid = x.extension_uuid "
               "where x.domain_uuid = %s and length(coalesce(x.record_name,'')) = 0 and x.bridge_uuid::text ~ '^[0-9a-fA-F-]{36}$' "
               "and x.billsec >= %s and x.destination_number ~ ';ext=[0-9]+$' "
               "and not exists (select 1 from v_pbx_ci_calls c where c.xml_cdr_uuid = x.xml_cdr_uuid) ")
        args = [s["domain_uuid"], max(60, int(s["min_duration_s"] or 60))]
        if only:
            sql += "and x.xml_cdr_uuid = any(%s::uuid[]) "
            args.append(list(only))
        else:
            sql += "and x.start_stamp > %s and x.start_stamp > now() - interval '2 days' "
            args.append(s["watermark"])
        sql += "order by x.start_stamp desc limit %s"
        args.append(limit)
        for r in q(conn, sql, args):
            short = str(r["xml_cdr_uuid"])[:8]
            path = find_inbound_recording(s["domain_name"], r["bridge_uuid"], r["start_stamp"])
            if not path:
                continue                      # call predates inbound recording
            if one(conn, "select 1 as x from v_pbx_ci_calls where source_path = %s", (path,)):
                continue
            if do_stable_wait and not stable(path):
                log.info("skip %s not stable yet", short); continue
            internal = bool(r["internal"]) or classify.number_match(nums, r["caller_id_number"], r["destination_number"])
            if one(conn, "select 1 as x from v_pbx_ci_calls where xml_cdr_uuid = %s", (r["xml_cdr_uuid"],)):
                continue
            row = one(conn, "insert into v_pbx_ci_calls (uuid, domain_uuid, xml_cdr_uuid, status, source_path, source_size, duration_s, "
                            "agent_extension_uuid, agent_extension, agent_source, direction, start_stamp, internal, insert_date, update_date) values (%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,now(),now()) "
                            "returning uuid",
                      (new_uuid(), s["domain_uuid"], r["xml_cdr_uuid"], 'internal' if internal else 'queued', path, os.stat(path).st_size, r["billsec"],
                       r["extension_uuid"], r["extension"], 'extension_uuid', 'inbound', r["start_stamp"], internal))
            if row:
                queued.append(str(r["xml_cdr_uuid"]))
    return queued
