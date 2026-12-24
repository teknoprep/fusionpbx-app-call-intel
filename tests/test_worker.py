import json, os, sys, unittest
sys.path.insert(0, os.path.join(os.path.dirname(__file__), "..", "worker"))
import discover, tempfile, datetime
import common, dsp, transcribe, score
from providers import openrouter

S = {"transcribe_model_primary": "nvidia/nemotron-3.5-transcribe", "transcribe_model_secondary": "deepgram/nova-3", "agent_channel": 0}


def resp(spk=True):
    sg = [{"start": 0, "end": 2, "text": "hello there", **({"speaker": "A"} if spk else {})},
          {"start": 2, "end": 4, "text": "hi how are you", **({"speaker": "B"} if spk else {})}]
    wd = [{"word": "hello", "start": 0, "end": 1}, {"word": "there", "start": 1, "end": 2},
          {"word": "hi", "start": 2, "end": 2.5}, {"word": "how", "start": 2.5, "end": 3}, {"word": "are", "start": 3, "end": 3.5}, {"word": "you", "start": 3.5, "end": 4}]
    return {"segments": sg, "words": wd, "text": "hello there hi how are you", "language": "en"}


class T(unittest.TestCase):
    def test_find_inbound_recording(self):
        g = "aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee"
        with tempfile.TemporaryDirectory() as root:
            d = os.path.join(root, "pbx.example.com", "archive", "2026", "Mar", "04")
            os.makedirs(d)
            f = "pbx.example.com_INBOUND_CUST_5551234_GUID_%s_x.mp3" % g
            open(os.path.join(d, f), "w").close()
            ts = datetime.datetime(2026, 3, 5, 0, 10)   # next day: found via -1 day
            self.assertEqual(discover.find_inbound_recording("pbx.example.com", g, ts, root), os.path.join(d, f))
            self.assertIsNone(discover.find_inbound_recording("pbx.example.com", g, datetime.datetime(2026, 3, 9), root))
            self.assertIsNone(discover.find_inbound_recording("nope.example.com", g, ts, root))

    def test_primary_ok(self):
        calls = []
        n, m, r = transcribe.transcribe_audio("k", "f", 100, S, lambda k, p, mo: calls.append(mo) or resp())
        self.assertEqual((m, r, calls), (S["transcribe_model_primary"], None, [S["transcribe_model_primary"]]))
        self.assertEqual([w["spk"] for w in n["words"]], [0, 0, 1, 1, 1, 1])

    def test_fallback_long(self):
        calls = []
        n, m, r = transcribe.transcribe_audio("k", "f", 3601, S, lambda k, p, mo: calls.append(mo) or resp())
        self.assertEqual((m, r, calls), ("deepgram/nova-3", "duration>3600", ["deepgram/nova-3"]))

    def test_fallback_no_speakers(self):
        def fn(k, p, mo): return resp(spk=(mo == "deepgram/nova-3"))
        n, m, r = transcribe.transcribe_audio("k", "f", 100, S, fn)
        self.assertEqual((m, r), ("deepgram/nova-3", "no_speaker_segments"))

    def test_fallback_error_after_one_retry(self):
        calls = []
        def fn(k, p, mo):
            calls.append(mo)
            if mo == S["transcribe_model_primary"]: raise RuntimeError("boom")
            return resp()
        n, m, r = transcribe.transcribe_audio("k", "f", 100, S, fn)
        self.assertEqual(calls.count(S["transcribe_model_primary"]), 2)   # one retry
        self.assertEqual((m, r), ("deepgram/nova-3", "error:RuntimeError"))

    def test_speaker_map(self):
        en = {"step": 0.1, "ch": [[-20] * 20 + [-80] * 20, [-80] * 20 + [-20] * 20]}
        segs = [{"s": 0, "e": 2, "spk": 0}, {"s": 2, "e": 4, "spk": 1}]
        self.assertEqual(dsp.speaker_map(segs, en, 0), {"0": "agent", "1": "customer"})
        self.assertEqual(dsp.speaker_map(segs, en, 1), {"0": "customer", "1": "agent"})
        self.assertEqual(dsp.speaker_map(segs, {"step": 0.1, "ch": [[-20] * 40]}, 0), {})   # mono -> unknown

    def test_request_shape(self):
        seen = {}
        class R:
            def raise_for_status(self): pass
            def json(self): return {}
        class Sess:
            def post(self, url, **kw): seen.update(url=url, **kw); return R()
        open("/tmp/_pci_t.mp3", "wb").write(b"x")
        openrouter.transcribe("SECRET", "/tmp/_pci_t.mp3", "m", session=Sess())
        self.assertEqual(seen["url"], "https://openrouter.ai/api/v1/audio/transcriptions")
        d = dict((k, v) for k, v in seen["data"] if k != "timestamp_granularities[]")
        self.assertEqual(json.loads(d["provider"]), {"data_collection": "deny"})
        self.assertEqual([v for k, v in seen["data"] if k == "timestamp_granularities[]"], ["segment", "word"])
        self.assertEqual((d["diarize"], d["response_format"], d["language"]), ("true", "verbose_json", "en"))
        self.assertNotIn("SECRET", json.dumps(seen["data"]))

    QN = {"questions": [{"id": "a", "text": "x", "type": "yes_no", "weight": 1}, {"id": "b", "text": "y", "type": "scale_1_5", "weight": 3}]}
    TR = {"words": [{"w": "hello", "s": 0, "e": 1, "spk": 0}], "speaker_map": {}, "text": "Hello there, how can I help you today?"}

    def _chat(self, content):
        return lambda k, body: {"choices": [{"message": {"content": json.dumps(content) if not isinstance(content, str) else content}}], "usage": {"prompt_tokens": 5, "completion_tokens": 3}}

    def test_score_grounded_and_flags(self):
        good = {"summary": "s", "topic": "t", "resolved": "no", "issues": [], "action_items": [], "outcomes": [], "answers": [
            {"id": "a", "applicable": True, "answer": 1, "evidence": ["Hello there, how can I help"], "reason": "r"},
            {"id": "b", "applicable": True, "answer": 5, "evidence": ["I will fix everything immediately"], "reason": "r"}]}
        res, flags, total, _ = score.score_call({}, self.TR, self.QN, "m", "k", self._chat(good))
        self.assertEqual(total, 100.0)
        self.assertEqual([f["type"] for f in flags], ["ungrounded_quote"])   # invented quote flagged, call kept

    def test_score_invalid_json_kept_as_flag(self):
        res, flags, total, _ = score.score_call({}, self.TR, self.QN, "m", "k", self._chat("not json"))
        self.assertIsNone(res); self.assertEqual(len(flags), 2)
        bad = {"summary": "s", "answers": [{"id": "a"}]}                       # schema violation
        res, flags, total, _ = score.score_call({}, self.TR, self.QN, "m", "k", self._chat(bad))
        self.assertIsNone(res)

    def test_placeholder_or_empty_answers_rejected_and_retried(self):
        ph = {"summary": "placeholder", "answers": []}
        res, flags, total, _ = score.score_call({}, self.TR, self.QN, "m", "k", self._chat(ph))
        self.assertIsNone(res); self.assertEqual([f["type"] for f in flags], ["invalid_response", "invalid_response"])
        good = {"summary": "s", "answers": [{"id": "a", "applicable": True, "answer": 1, "evidence": ["Hello there"], "reason": "r"},
                                           {"id": "b", "applicable": True, "answer": 5, "evidence": [], "reason": "r"}]}
        calls = {"n": 0}
        def chat(k, body):
            calls["n"] += 1
            c = ph if calls["n"] == 1 else good
            return {"choices": [{"message": {"content": json.dumps(c)}}], "usage": {}}
        res, flags, total, _ = score.score_call({}, self.TR, self.QN, "m", "k", chat)
        self.assertIsNotNone(res); self.assertEqual([f["type"] for f in flags if f["type"] == "invalid_response"], ["invalid_response"])

    # ---- grading / sentiment ----
    STEREO_TR = {"words": [{"w": "hello", "s": 0.0, "e": 0.5, "spk": 0}, {"w": "hi", "s": 31.0, "e": 31.5, "spk": 1}],
                 "speaker_map": {}, "text": "hello hi"}
    ENERGY = {"step": 0.1, "ch": [[-20] * 10 + [-90] * 400, [-90] * 310 + [-20] * 10 + [-90] * 90]}
    INS = {"topic": "billing", "resolved": "yes", "issues": [{"text": "wrong charge", "quote": "hello"}],
           "action_items": [], "outcomes": [{"text": "greeted", "quote": "hi"}]}
    GOOD = {**INS, "summary": "s", "answers": [{"id": "a", "applicable": True, "answer": 1, "evidence": ["hello"], "reason": "r"},
                                       {"id": "b", "applicable": True, "answer": 5, "evidence": [], "reason": "r"}]}

    def test_grade_points_recompute(self):
        import grading
        self.assertEqual([grading.grade_for(x) for x in (100, 90, 89.9, 80, 79.94, 70, 60, 59.9, 0)], ["A", "A", "B", "B", "C", "C", "D", "F", "F"])
        self.assertEqual((grading.item_points(1, "yes_no"), grading.item_points(0, "yes_no"), grading.item_points(3, "scale_1_5")), (100.0, 0.0, 50.0))
        items = grading.build_items(self.GOOD, self.QN, self.STEREO_TR["words"])
        self.assertEqual(grading.recompute(items), score.total_score(self.GOOD, self.QN))
        na = {"summary": "s", "answers": [dict(self.GOOD["answers"][0], applicable=False), self.GOOD["answers"][1]]}
        self.assertEqual(grading.recompute(grading.build_items(na, self.QN, [])), score.total_score(na, self.QN))   # N/A drops out

    def test_duplicate_answer_ids_total_matches_items(self):
        import grading
        dup = dict(self.GOOD, answers=self.GOOD["answers"] + [{"id": "b", "applicable": True, "answer": 1, "evidence": [], "reason": "dup"},
                                                              {"id": "a", "applicable": True, "answer": 0, "evidence": [], "reason": "dup"}])
        res, flags, total, _ = score.score_call({}, self.TR, self.QN, "m", "k", self._chat(dup))
        self.assertEqual([a["id"] for a in res["answers"]], ["a", "b"])
        self.assertEqual(total, grading.recompute(grading.build_items(res, self.QN, self.TR["words"])))
        self.assertEqual(total, 100.0)
        self.assertIn("duplicate_answers", [f["type"] for f in flags])

    def test_sentiment_stored_and_bad_array_keeps_score(self):
        ok = dict(self.GOOD, agent_channel=0, sentiment=[{"t": 0, "spk": "a", "s": 0.4, "l": "pos"}, {"t": 30, "spk": "c", "s": -0.5, "l": "neg"}])
        res, flags, total, _ = score.score_call({"duration_s": 60}, self.STEREO_TR, self.QN, "m", "k", self._chat(ok), self.ENERGY, 0)
        self.assertEqual(total, 100.0); self.assertEqual(len(res["sentiment"]), 2); self.assertEqual(flags, [])
        for bad in ("nope", [{"t": 0, "spk": "x", "s": 0, "l": "neu"}], [{"t": 0, "spk": "a", "s": 7, "l": "pos"}], [{"t": 0}]):
            res, flags, total, _ = score.score_call({"duration_s": 60}, self.STEREO_TR, self.QN, "m", "k", self._chat(dict(self.GOOD, sentiment=bad)), self.ENERGY, 0)
            self.assertEqual(total, 100.0); self.assertEqual(res["sentiment"], [])
            self.assertIn("invalid_sentiment", [f["type"] for f in flags])
        res, flags, total, _ = score.score_call({"duration_s": 60}, self.STEREO_TR, self.QN, "m", "k", self._chat(self.GOOD), self.ENERGY, 0)
        self.assertEqual(total, 100.0); self.assertIn("missing_sentiment", [f["type"] for f in flags])

    def test_prompt_markers_and_mono_has_no_sentiment(self):
        import toneextras
        roles = toneextras.word_roles(self.STEREO_TR["words"], {}, self.ENERGY, 0)
        self.assertEqual(roles, ["agent", "customer"])
        t = score.transcript_text(self.STEREO_TR["words"], {}, roles, markers=True)
        self.assertIn("[t=0]", t); self.assertIn("[t=30]", t); self.assertIn("[Customer]", t)
        self.assertNotIn("sentiment", score.build_body("m", self.QN, "x", sentiment=False)["messages"][0]["content"])
        self.assertEqual(score.transcript_text(self.TR["words"], {}), "[Speaker 1] hello")   # unchanged without roles

    def test_tone_extras(self):
        import toneextras
        ov, ls = toneextras.overlap_and_silence({"step": 0.1, "ch": [[-20] * 20 + [-90] * 10, [-90] * 10 + [-20] * 10 + [-90] * 10]})
        self.assertEqual((ov, ls), (50.0, 1.0))   # 10 of 20 active frames overlap; 1.0 s of silence at the end
        words = [{"w": "w", "s": i * 0.5, "e": i * 0.5 + 0.4, "spk": 0} for i in range(40)]     # 40 words in ~20 s
        self.assertAlmostEqual(toneextras.wpm_by_role(words, ["agent"] * 40)["agent"], 40 / (19.9 / 60), delta=1)
        self.assertEqual(toneextras.wpm_by_role(words, [None] * 40), {"agent": None, "customer": None})

    def test_insights_validated_per_field_score_kept(self):
        self.assertEqual(score.canonical_topic("  auction  ", ["Auction", "Archiving"]), "Auction")
        self.assertEqual(score.canonical_topic("Auction bid display issue", ["Auction"]), "Auction")
        self.assertEqual(score.canonical_topic("Call transfer failure"), "Call transfer")
        rule = score.topic_rule(["Auction", "Archiving"])
        self.assertIn("Existing topics: Auction; Archiving", rule)
        self.assertIn("ONE or TWO words", rule)
        self.assertIn("Existing topics: Auction; Archiving", score.build_body("m", self.QN, "x", topics=["Auction", "Archiving"])["messages"][0]["content"])
        run = lambda r: score.score_call({"duration_s": 60}, self.STEREO_TR, self.QN, "m", "k", self._chat(r), self.ENERGY, 0)
        res, flags, total, _ = run(dict(self.GOOD, sentiment=[]))
        ins = res["insights"]
        self.assertEqual((ins["topic"], ins["resolved"], total), ("billing", "yes", 100.0))
        self.assertEqual(ins["issues"], [{"text": "wrong charge", "quote": "hello", "t": 0.0}])
        self.assertEqual(ins["outcomes"][0]["t"], 31.0)                       # located in the word list, not by the model
        bad = dict(self.GOOD, sentiment=[], resolved="maybe", topic=5, issues="x",
                   action_items=[{"text": "ok", "quote": "never said this"}, {"nope": 1}], outcomes=None)
        res, flags, total, _ = run(bad)
        ins = res["insights"]
        self.assertEqual(total, 100.0)                                         # a bad new field never drops the score
        self.assertEqual((ins["topic"], ins["resolved"], ins["issues"], ins["outcomes"]), (None, None, [], []))
        self.assertEqual(ins["action_items"], [{"text": "ok", "quote": "never said this", "t": None}])
        self.assertEqual(sorted({f["field"] for f in flags if f["type"] == "invalid_insight"}), ["action_items", "issues", "outcomes", "resolved", "topic"])
        self.assertIn("ungrounded_quote", [f["type"] for f in flags])
        res, flags, total, _ = run({"summary": "s", "answers": self.GOOD["answers"]})     # insights missing altogether
        self.assertEqual(total, 100.0); self.assertEqual(res["insights"]["summary"], "s")

    def test_schema_sent_to_model_is_strict_complete(self):
        for sent in (True, False):
            sch = score.build_body("m", self.QN, "x", sentiment=sent)["response_format"]["json_schema"]["schema"]
            self.assertEqual(sorted(sch["required"]), sorted(sch["properties"]))
            for k in ("topic", "resolved", "issues", "action_items", "outcomes", "summary"):
                self.assertIn(k, sch["properties"])

    def test_dsp_activity(self):
        # 1 s per 10 frames. agent talks 0-4 s, customer starts at 3 s (overlap 1.0 s) and talks to 6 s, then 2 s of silence
        a = [-20] * 40 + [-90] * 40
        c = [-90] * 30 + [-20] * 30 + [-90] * 20
        en = {"step": 0.1, "ch": [a, c]}
        r = dsp.call_activity(en, 0)
        self.assertEqual((r["nontalk_s"], r["nontalk_pct"]), (2.0, 25.0))
        self.assertEqual((r["talk_agent_s"], r["talk_customer_s"], r["talk_agent_pct"]), (4.0, 3.0, 57.1))
        self.assertEqual((r["interruptions_count"], r["interruptions_s"]), (1, 1.0))
        self.assertEqual(r["interruptions"], [{"t": 3.0, "by": "customer", "s": 1.0}])
        r1 = dsp.call_activity(en, 1)                                           # roles swap with the agent channel
        self.assertEqual(r1["interruptions"][0]["by"], "agent"); self.assertEqual(r1["talk_agent_s"], 3.0)
        short = dsp.call_activity({"step": 0.1, "ch": [[-20] * 40 + [-90] * 20, [-90] * 30 + [-20] * 5 + [-90] * 25]}, 0)
        self.assertEqual(short["interruptions_count"], 0)                       # 0.5 s overlap is not more than 0.5 s
        mono = dsp.call_activity({"step": 0.1, "ch": [a]}, 0)
        self.assertEqual((mono["nontalk_s"], mono["interruptions_count"], mono["talk_agent_s"]), (4.0, None, None))
        self.assertIsNone(dsp.loudness_per_second({"step": 0.1, "ch": [a]}, 0))
        ld = dsp.loudness_per_second(en, 0)
        self.assertEqual((len(ld["agent"]), ld["agent"][:5], ld["customer"][2:4]), (8, [-20, -20, -20, -20, -90], [-90, -20]))

    def test_sentiment_quarters_and_trend(self):
        import analytics
        w = lambda t, spk, s: {"t": t, "t_end": t + 30, "spk": spk, "s": s}
        e = [w(0, "a", 0.2), w(30, "a", 0.4), w(60, "a", 0.0), w(90, "a", 0.2), w(0, "c", -0.6), w(30, "c", -0.2), w(60, "c", 0.2), w(90, "c", 0.4)]
        r = analytics.sentiment_quarters(e, 120)
        self.assertEqual(r["customer"]["q"], [-3.0, -1.0, 1.0, 2.0]); self.assertEqual(r["customer"]["overall"], -0.25)
        self.assertEqual((r["trend"], r["trend_delta"]), ("up", 5.0)); self.assertEqual(r["agent"]["overall"], 1.0)
        flat = [w(0, "c", 0.04), w(90, "c", 0.1)]
        self.assertEqual(analytics.sentiment_quarters(flat, 120)["trend"], "flat")          # delta 0.3
        self.assertEqual(analytics.sentiment_quarters([w(0, "c", 0.1), w(90, "c", -0.1)], 120)["trend"], "down")  # delta -1.0
        edge = analytics.sentiment_quarters([w(0, "c", 0.0), w(90, "c", 0.08)], 120)         # delta exactly 0.4 -> up
        self.assertEqual((edge["trend_delta"], edge["trend"]), (0.4, "up"))
        self.assertIsNone(analytics.sentiment_quarters([w(0, "a", 0.5)], 120)["trend"])      # no customer
        self.assertIsNone(analytics.sentiment_quarters([], 120))

    def test_categories(self):
        import analytics
        words = [{"w": x, "s": i, "e": i + 0.5, "spk": 0} for i, x in enumerate(
            "I want to cancel my account, I am very Frustrated! Can I speak to a manager? cancellation fee, too much".split())]
        roles = ["customer"] * len(words); roles[0] = "agent"
        cats = [{"name": "Cancellation", "match_type": "keyword", "terms": "cancel, cancellation", "alert": True, "uuid": "1"},
                {"name": "Escalation", "match_type": "phrase", "terms": "speak to a manager", "alert": False, "uuid": "2"},
                {"name": "Prefix", "match_type": "keyword", "terms": "cancel*", "alert": False, "uuid": "3"},
                {"name": "None", "match_type": "keyword", "terms": "invoice", "alert": False, "uuid": "4"}]
        found = {c["name"]: m for c, m in analytics.categorise(cats, words, roles)}
        self.assertEqual([(m["t"], m["term"], m["spk"]) for m in found["Cancellation"]], [(3.0, "cancel", "customer"), (16.0, "cancellation", "customer")])
        self.assertEqual([m["t"] for m in found["Escalation"]], [12.0]); self.assertEqual(len(found["Prefix"]), 2)
        self.assertNotIn("None", found)
        roles[3] = "ivr"                                                                       # IVR words never match
        self.assertEqual(len({c["name"]: m for c, m in analytics.categorise(cats, words, roles)}["Cancellation"]), 1)

    GREET = ("Thank you for calling Acme. For sales, press one. For... Your call is being transferred. [on-hold music] Insurance office. "
             "Hi is Holly there. Yes speaking.").split()

    def _greet_words(self):
        ts = [0, .2, .4, .6, 1, 1.2, 1.4, 1.6, 1.8, 4.5, 4.7, 4.9, 5.1, 5.3, 8, 8.2]     # "For..." then a 3 s gap
        txt = ["Thank", "you", "for", "calling", "Acme.", "For", "sales,", "press", "one.", "Your", "call", "is", "being", "transferred.", "[on-hold music]", "Insurance"]
        return [{"w": w, "s": t, "e": t + .2, "spk": (1 if w == "[on-hold music]" else 2 if w == "Insurance" else 0)} for w, t in zip(txt, ts)] + \
               [{"w": "office.", "s": 8.5, "e": 8.7, "spk": 2}, {"w": "Hi", "s": 9.5, "e": 9.6, "spk": 0}]

    def test_mark_ivr_never_all_ivr_without_agent(self):
        words = [{"w": "thank you for calling", "s": 0, "e": 3, "spk": 0}, {"w": "press one", "s": 3, "e": 5, "spk": 1}]
        self.assertEqual(dsp.mark_ivr({"0": "customer", "1": "customer"}, words), {"0": "customer", "1": "customer"})
        self.assertEqual(dsp.mark_ivr({}, words), {})

    def test_mark_ivr_needs_agent_and_prompt_text(self):
        words = [{"w": "welcome to acme press one", "s": 0, "e": 3, "spk": 0}, {"w": "hello how can i help", "s": 3, "e": 4, "spk": 1},
                 {"w": "hi i need help", "s": 4, "e": 6, "spk": 2}, {"w": "sure", "s": 6, "e": 7, "spk": 1}]
        m = dsp.mark_ivr({"0": "customer", "1": "agent", "2": "customer"}, words)
        self.assertEqual(m, {"0": "ivr", "1": "agent", "2": "customer"})
        words[0]["w"] = "um hello is anyone there"                  # before the agent but not a prompt -> stays customer
        self.assertEqual(dsp.mark_ivr({"0": "customer", "1": "agent"}, words)["0"], "customer")

    def test_ivr_prefix_flags_any_cluster(self):
        import toneextras
        words = self._greet_words()
        roles = toneextras.word_roles(words, {"0": "customer", "1": "agent", "2": "agent"}, None, 0)
        self.assertEqual(roles[:15], ["ivr"] * 15)                  # greeting, menu, "For...", transferred, hold music
        self.assertEqual(roles[15:], ["agent", "agent", "customer"])  # first real agent word onwards untouched
        self.assertNotIn("ivr", toneextras.word_roles(words, {"0": "customer"}, None, 0))   # no agent -> nothing flagged
        t = score.transcript_text(words, {"0": "customer", "1": "agent", "2": "agent"}, roles)
        self.assertTrue(t.startswith("[IVR] Thank you for calling")); self.assertIn("[Speaker 3 - agent] Insurance", t)

    # ---- per-word channel roles / per-call agent channel ----
    def _call_words(self):
        """IVR on ch0, then Jordan on ch0, then Alex on ch1 (agent = ch1); 1.0 s per sentence, 0.1 s steps."""
        def sent(text, t0, ch):
            ws = text.split(); return [{"w": w, "s": round(t0 + i * 0.2, 2), "e": round(t0 + i * 0.2 + 0.15, 2), "spk": 0, "_c": ch} for i, w in enumerate(ws)]
        ws = (sent("Thank you for calling Acme, press one for sales.", 0, 0) + sent("Acme Commercial Loc, this is Jordan.", 3, 0)
              + sent("Hey Jordan, this is Alex from Example.", 6, 1) + sent("Sure, how can I help?", 9, 0))
        n = int(max(w["e"] for w in ws) / 0.1) + 2
        ch = [[-90] * n, [-90] * n]
        for w in ws:
            for i in range(int(w["s"] / 0.1), int(w["e"] / 0.1) + 1):
                ch[w["_c"]][i] = -20
        for w in ws: del w["_c"]
        return ws, {"step": 0.1, "ch": ch}

    def test_word_channels_and_roles(self):
        import toneextras
        ws, en = self._call_words()
        chs = toneextras.word_channels(ws, en)
        self.assertEqual(chs[:3], [0, 0, 0])
        i = next(k for k, w in enumerate(ws) if w["w"] == "Alex")
        self.assertEqual(chs[i], 1)
        w4 = [{"w": "a", "s": 0.0, "e": 0.3}, {"w": "b", "s": 0.3, "e": 0.6}, {"w": "c", "s": 0.6, "e": 0.9}, {"w": "d", "s": 0.9, "e": 1.2}]
        solo4 = {"step": 0.1, "ch": [[-20] * 3 + [-90] * 3 + [-20] * 6, [-90] * 3 + [-20] * 3 + [-90] * 6]}
        self.assertEqual(toneextras.word_channels(w4, solo4), [0, 0, 0, 0])      # isolated flip smoothed
        self.assertIsNone(toneextras.word_channels(ws, {"step": 0.1, "ch": [en["ch"][0]]}))
        roles = toneextras.roles_from_channels(ws, chs, 1)
        txt = {}
        for w, r in zip(ws, roles): txt.setdefault(r, []).append(w["w"])
        self.assertEqual(" ".join(txt["ivr"]), "Thank you for calling Acme, press one for sales.")
        self.assertEqual(txt["customer"][:3], ["Acme", "Commercial", "Loc,"]); self.assertEqual(txt["agent"][0], "Hey")
        self.assertEqual(toneextras.roles_from_channels(ws, chs, 0)[0], "agent")        # other channel order -> other roles
        smap = toneextras.apply_roles(ws, chs, 1)
        self.assertEqual(ws[0]["r"], "ivr"); self.assertEqual(ws[0]["c"], 0); self.assertEqual(toneextras.word_roles(ws, {}, None, 0)[0], "ivr")
        self.assertEqual(smap, {"0": "customer"})

    def test_detect_agent_channel_fallback(self):
        import toneextras
        ws, en = self._call_words(); chs = toneextras.word_channels(ws, en)
        ch, src, sc = toneextras.detect_agent_channel(ws, chs, "Alex Morgan (extension 214)", 0)
        self.assertEqual((ch, src), (1, "heuristic"))
        chs_flip = [1 - c for c in chs]
        self.assertEqual(toneextras.detect_agent_channel(ws, chs_flip, "Alex Morgan", 1)[:2], (0, "heuristic"))
        sh = [{"w": w, "s": i * 0.3, "e": i * 0.3 + 0.2} for i, w in enumerate("Hi is Holly available it's Sam at Acme".split())]
        self.assertEqual(toneextras.detect_agent_channel(sh, [1] * len(sh), "Sam Miller", 0)[:2], (1, "heuristic"))
        self.assertEqual(toneextras.detect_agent_channel(sh[:3], [0, 0, 0], "Sam Miller", 1)[:2], (1, "settings"))   # no evidence -> settings

    def test_score_channel_mode_prompt_and_agent_channel(self):
        import toneextras
        ws, en = self._call_words(); tr = {"words": ws, "speaker_map": {}, "text": " ".join(w["w"] for w in ws)}
        seen = {}
        def chat(content):
            def f(k, body): seen["body"] = body; return {"choices": [{"message": {"content": json.dumps(content)}}], "usage": {}}
            return f
        good = dict(self.GOOD, sentiment=[], agent_channel=1)
        res, flags, total, _ = score.score_call({"duration_s": 20}, tr, self.QN, "m", "k", chat(good), en, 0, "Alex Morgan (extension 214)")
        body = seen["body"]; user = body["messages"][1]["content"]
        self.assertIn("[ch0] Thank you for calling", user); self.assertIn("[ch1] Hey Jordan", user); self.assertNotIn("[Agent]", user)
        self.assertIn("Alex Morgan (extension 214)", body["messages"][0]["content"])
        sch = body["response_format"]["json_schema"]["schema"]
        self.assertIn("agent_channel", sch["required"]); self.assertEqual(sch["properties"]["agent_channel"]["enum"], [0, 1])
        self.assertEqual(res["_agent"], {"channel": 1, "source": "llm"}); self.assertNotIn("agent_channel", res); self.assertEqual(total, 100.0)
        for bad in (2, "1", None, True):
            res, flags, total, _ = score.score_call({"duration_s": 20}, tr, self.QN, "m", "k", chat(dict(good, agent_channel=bad)), en, 0, "Alex Morgan")
            self.assertEqual(total, 100.0)                                   # a bad agent_channel never drops the score
            self.assertEqual(res["_agent"], {"channel": 1, "source": "heuristic"}); self.assertIn("invalid_agent_channel", [f["type"] for f in flags])
        res, flags, total, _ = score.score_call({"duration_s": 20}, tr, self.QN, "m", "k", chat({k: v for k, v in good.items() if k != "agent_channel"}), en, 0, "Alex Morgan")
        self.assertEqual((total, res["_agent"]["channel"]), (100.0, 1))
        man = dict(tr, agent_channel=1, agent_channel_source="manual")      # known channel: roles labelled directly, nothing asked
        score.score_call({"duration_s": 20}, man, self.QN, "m", "k", chat(self.GOOD), en, 0)
        self.assertIn("[IVR] Thank you for calling", seen["body"]["messages"][1]["content"])
        self.assertNotIn("agent_channel", seen["body"]["response_format"]["json_schema"]["schema"]["required"])
        for src in ("voice_match", "voice_extension"):                     # voice-derived channels are kept on a re-score
            vm = dict(tr, agent_channel=1, agent_channel_source=src)
            res, _, _, _ = score.score_call({"duration_s": 20}, vm, self.QN, "m", "k", chat(self.GOOD), en, 0)
            self.assertEqual(res["_agent"], {"channel": 1, "source": src})
            self.assertNotIn("agent_channel", seen["body"]["response_format"]["json_schema"]["schema"]["required"])

    def test_agent_channel_setting_modes(self):
        self.assertEqual([common.manual_channel(v) for v in (-1, "-1", None, 0, "1", 1, 2, "x")], [None, None, None, 0, 1, 1, None, None])
        self.assertEqual([common.channel_default(v) for v in (-1, None, 0, 1)], [0, 0, 0, 1])      # never negative: chans[-1] would be channel 1

    def test_score_guidance_in_prompt(self):
        qn = {"questions": [dict(self.QN["questions"][0], guidance="Look for the company name."), self.QN["questions"][1]]}
        body = score.build_body("m", qn, "t")
        u = body["messages"][1]["content"]
        self.assertIn("Scoring guidance: Look for the company name.", u); self.assertEqual(u.count("Scoring guidance"), 1)

    def test_score_rules_in_prompt(self):
        body = score.build_body("m", self.QN, "t")
        sysm = body["messages"][0]["content"]
        for frag in ("VERBATIM", "applicable=false", "answer 1 only when", "4 = good service: listens without interrupting"):
            self.assertIn(frag, sysm)
        props = body["response_format"]["json_schema"]["schema"]["properties"]["answers"]["items"]
        self.assertEqual(props["required"][-1], "answer")                # evidence and reason are written before the answer
        self.assertEqual(set(props["required"]), set(props["properties"]))

    def test_agent_channel_arbitration(self):
        ws, en = self._call_words(); tr = {"words": ws, "speaker_map": {}, "text": " ".join(w["w"] for w in ws)}
        calls = []
        def chat(first, arb):
            def f(k, body):
                name = body["response_format"]["json_schema"]["name"]
                calls.append((name, "[Agent]" in body["messages"][-1]["content"]))
                c = {"agent_channel": arb, "reason": "r"} if name == "agent_channel" else dict(self.GOOD, sentiment=[], agent_channel=first)
                return {"choices": [{"message": {"content": json.dumps(c)}}], "usage": {"prompt_tokens": 10, "completion_tokens": 2, "cost": 0.001}}
            return f
        # scoring says 0 (wrong, the heuristic sees 1); the plain question says 1 -> scored again with roles known
        res, flags, total, usage = score.score_call({"duration_s": 20}, tr, self.QN, "m", "k", chat(0, 1), en, 0, "Alex Morgan (extension 214)")
        self.assertEqual(res["_agent"], {"channel": 1, "source": "llm"}); self.assertEqual(total, 100.0)
        self.assertEqual(calls, [("call_score", False), ("agent_channel", False), ("call_score", True)])
        self.assertEqual(usage["prompt_tokens"], 30); self.assertAlmostEqual(usage["cost"], 0.003)
        self.assertIn("agent_channel_arbitrated", [f["type"] for f in flags])
        calls.clear()       # the arbiter confirms the scoring answer -> kept, no second scoring
        res, flags, total, _ = score.score_call({"duration_s": 20}, tr, self.QN, "m", "k", chat(0, 0), en, 0, "Alex Morgan")
        self.assertEqual(res["_agent"]["channel"], 0); self.assertEqual([c[0] for c in calls], ["call_score", "agent_channel"])
        calls.clear()       # scoring agrees with the heuristic -> no arbitration
        score.score_call({"duration_s": 20}, tr, self.QN, "m", "k", chat(1, 0), en, 0, "Alex Morgan")
        self.assertEqual([c[0] for c in calls], ["call_score"])

    def test_lead_glitch_and_bracket_ivr(self):
        import toneextras
        txt = ("Thank you for calling Acme Business Solutions. Please listen carefully. Press one for support. This call may be recorded for "
               "quality purposes. [on-hold music] Acme Commercial Loc, this is Jordan. Can I help you? Hey, Jordan, this is A.").split()
        ws = [{"w": w, "s": round(i * 0.4, 2), "e": round(i * 0.4 + 0.3, 2), "spk": 0} for i, w in enumerate(txt)]
        chs = [1] * 4 + [0] * (len(ws) - 4 - 5) + [1] * 5                       # "Thank you for calling" glitches onto the agent channel
        roles = toneextras.roles_from_channels(ws, chs, 1)
        self.assertEqual(roles[:24], ["ivr"] * 24)                              # prompt, recording notice and [on-hold music]
        self.assertEqual(set(roles[24:34]), {"customer"}); self.assertEqual(set(roles[-5:]), {"agent"})
        ok = [{"w": w, "s": i * 0.4, "e": i * 0.4 + 0.3} for i, w in enumerate("Thank you for calling Example this is Sam. Hi Sam".split())]
        self.assertEqual(toneextras.roles_from_channels(ok, [1] * 4 + [1] * 4 + [0] * 2, 1)[0], "agent")   # a real inbound greeting stays agent

    def test_internal_numbers_last10(self):
        import classify
        n10 = "555" + "010" + "0100"
        n11 = "1" + n10
        other = "1" + "555" + "010" + "0099"
        formatted = "+1 (" + n10[:3] + ") " + n10[3:6] + "-" + n10[6:]
        nums = classify.number_set(n11 + ", " + n10 + "\n" + formatted)
        self.assertEqual(nums, {n10})
        self.assertTrue(classify.number_match(nums, other, formatted))
        self.assertFalse(classify.number_match(nums, other, "211", ""))
        self.assertEqual(classify.number_set(""), set())

    def test_alert_rules(self):
        import alerts
        call = {"status": "done", "internal": False, "duration_s": 120}
        sc = {"grade": "F", "total_score": 40}; ins = {"resolved": "no"}
        r = alerts.evaluate(call, sc, ins, {"customer_overall": -0.7}, [{"name": "Complaint", "alert": True, "match_count": 2}, {"name": "Billing", "alert": False}])
        self.assertEqual(sorted(r), ["alert_category", "low_score", "negative_customer", "unresolved_negative"])
        self.assertEqual([c["name"] for c in r["alert_category"]["categories"]], ["Complaint"])
        self.assertEqual(alerts.evaluate(call, {"grade": "B", "total_score": 85}, {"resolved": "yes"}, {"customer_overall": -0.5}, []), {})
        self.assertEqual(sorted(alerts.evaluate(call, None, ins, {"customer_overall": -0.4}, [])), ["unresolved_negative"])
        for bad in (dict(call, internal=True), dict(call, duration_s=59), dict(call, status="skipped")):
            self.assertEqual(alerts.evaluate(bad, sc, ins, {"customer_overall": -3}, []), {})

    def test_path_guard(self):
        self.assertTrue(common.safe_under_root("/var/lib/pbx_call_intel/d/x.mp3"))
        for p in ("/usr/local/freeswitch/recordings/x.mp3", "/var/lib/pbx_call_intel/../x", "/var/lib/pbx_call_intelx/a", "", None):
            self.assertFalse(common.safe_under_root(p), p)


class V(unittest.TestCase):
    def tone(self, f0, n=16000 * 6, seed=0):
        import numpy as np
        r = np.random.RandomState(seed); t = np.arange(n) / 16000.0
        x = sum(np.sin(2 * np.pi * f0 * k * t) / k for k in range(1, 12)) * (0.5 + 0.5 * np.sin(2 * np.pi * 3 * t) ** 2)
        return (0.3 * x + 0.01 * r.randn(n)).astype("float32")

    def test_shape_norm_bytes(self):
        import numpy as np, voiceprint
        v = voiceprint.voiceprint(self.tone(120))
        self.assertEqual(v.shape, (voiceprint.DIMS,))
        self.assertAlmostEqual(float(np.linalg.norm(v)), 1.0, places=5)
        self.assertTrue(np.allclose(voiceprint.from_bytes(voiceprint.to_bytes(v)), v))

    def test_similarity(self):
        import voiceprint
        a, b, c = (voiceprint.voiceprint(self.tone(120, seed=1)), voiceprint.voiceprint(self.tone(120, seed=2)), voiceprint.voiceprint(self.tone(220, seed=3)))
        self.assertGreater(voiceprint.cosine(a, b), voiceprint.cosine(a, c))

    def test_silence_none(self):
        import numpy as np, voiceprint
        self.assertIsNone(voiceprint.voiceprint(np.zeros(16000 * 5, dtype="float32")))
        self.assertIsNone(voiceprint.voiceprint(np.zeros(100, dtype="float32")))


class AgentPersonTests(unittest.TestCase):
    ROSTER = ["Sam Miller", "Alex Morgan"]

    def words(self, text="Thank you for calling Example Office this is Mark how can I help you"):
        return [{"w": w, "s": i * 0.3, "e": i * 0.3 + 0.2, "r": "agent", "c": 1} for i, w in enumerate(text.split())]

    def setUp(self):
        import agent_person, agent_label
        self.ap = agent_person
        self.saved = (agent_person.q, agent_person.record_usage, agent_label.staff, agent_label.ext_name)
        self.stored, self.usage = [], []
        agent_person.q = lambda conn, sql, args=None: self.stored.append((sql, args)) or []
        agent_person.record_usage = lambda *a, **k: self.usage.append(a)
        agent_label.staff = lambda conn, d: list(self.ROSTER)
        agent_label.ext_name = lambda conn, call: "Example Office"
        self.call = {"uuid": "c1", "domain_uuid": "d1"}
        self.tr = {"uuid": "t1", "words": self.words()}

    def tearDown(self):
        import agent_label
        self.ap.q, self.ap.record_usage, agent_label.staff, agent_label.ext_name = self.saved

    def chat(self, content, calls=None):
        def f(k, body):
            if calls is not None: calls.append(body)
            return {"choices": [{"message": {"content": json.dumps(content)}}], "usage": {"prompt_tokens": 5, "completion_tokens": 2, "cost": 0.0002}}
        return f

    def ident(self, content, **st):
        return self.ap.identify(None, self.call, self.tr, dict({"agent_person_ai": True, "score_model_primary": "m"}, **st), "k", self.chat(content))

    def test_off_makes_no_call(self):
        calls = []
        for off in (False, None):
            self.assertIsNone(self.ap.identify(None, self.call, self.tr, {"agent_person_ai": off}, "k", self.chat({}, calls)))
        self.assertEqual((calls, self.stored, self.usage), ([], [], []))

    def test_generic_label_rejected(self):
        r = self.ident({"person": "Example Office", "matched_staff": None, "source": "spoken", "confidence": 0.95,
                        "evidence": ["Example Office"], "reason": "x"})
        self.assertIsNone(r["person"]); self.assertEqual((r["source"], r["confidence"]), ("unknown", 0.0))
        self.assertEqual(self.stored[0][1][1], "ai_unknown")

    def test_outside_roster_name_accepted(self):
        calls = []
        r = self.ap.identify(None, self.call, self.tr, {"agent_person_ai": True, "score_model_primary": "m"}, "k",
                             self.chat({"person": "Mark", "matched_staff": None, "source": "spoken", "confidence": 0.92,
                                        "evidence": ["this is Mark"], "reason": "intro"}, calls))
        self.assertEqual((r["person"], r["matched_staff"], r["source"], r["confidence"]), ("Mark", None, "spoken", 0.92))
        sch = calls[0]["response_format"]["json_schema"]
        self.assertTrue(sch["strict"]); self.assertEqual(calls[0]["model"], "m")
        self.assertIn("Example Office", calls[0]["messages"][1]["content"]); self.assertIn("Sam Miller", calls[0]["messages"][1]["content"])
        self.assertEqual(self.stored[0][1][:3], ("Mark", "ai_spoken", 0.92)); self.assertEqual(self.usage[0][3], "agent_person")

    def test_roster_match_uses_full_name(self):
        r = self.ident({"person": "Sam", "matched_staff": "Sam Miller", "source": "spoken", "confidence": 0.9, "evidence": ["this is Mark"], "reason": ""})
        self.assertEqual((r["person"], r["matched_staff"]), ("Sam Miller", "Sam Miller"))

    def test_quote_not_found_lowers_confidence(self):
        r = self.ident({"person": "Mark", "matched_staff": None, "source": "spoken", "confidence": 0.95, "evidence": ["my name is Mark Twain"], "reason": ""})
        self.assertEqual(r["person"], "Mark"); self.assertLessEqual(r["confidence"], 0.4)
        r = self.ident({"person": "Mark", "matched_staff": None, "source": "spoken", "confidence": 0.95, "evidence": [], "reason": ""})
        self.assertLessEqual(r["confidence"], 0.4)

    def test_ai_failure_never_raises(self):
        def boom(k, body): raise RuntimeError("down")
        self.assertIsNone(self.ap.identify(None, self.call, self.tr, {"agent_person_ai": True, "score_model_primary": "m"}, "k", boom))
        self.assertEqual(self.stored[0][1][1], "ai_error")
        bad = lambda k, body: {"choices": [{"message": {"content": "not json"}}]}
        self.assertIsNone(self.ap.identify(None, self.call, self.tr, {"agent_person_ai": True, "score_model_primary": "m"}, "k", bad))
        # the scoring path is independent of the identification result
        QN = {"name": "q", "questions": [{"id": "a", "text": "t", "type": "yes_no", "weight": 1}]}
        tr = {"words": [{"w": "hello", "s": 0, "e": 1, "spk": 0}], "speaker_map": {}, "text": "hello"}
        good = {"summary": "s", "topic": "t", "resolved": "yes", "issues": [], "action_items": [], "outcomes": [],
                "answers": [{"id": "a", "applicable": True, "answer": 1, "evidence": ["hello"], "reason": "r"}]}
        res, flags, total, _ = score.score_call({}, tr, QN, "m", "k", self.chat(good))
        self.assertEqual(total, 100.0)

    def test_agent_text_window_and_cap(self):
        ws = self.words() + [{"w": "late", "s": 500, "e": 501, "r": "agent"}, {"w": "cust", "s": 1, "e": 2, "r": "customer"}]
        t = self.ap.agent_text(ws)
        self.assertNotIn("late", t); self.assertNotIn("cust", t)
        self.assertLessEqual(len(self.ap.agent_text([{"w": "x" * 50, "s": i * 0.1, "e": i * 0.1 + 0.05, "r": "agent"} for i in range(1000)])), 6000)


class LsaChannelTests(unittest.TestCase):
    def test_lsa_announcement_and_agent_intro(self):
        import toneextras
        a = "Call from Google Local Services Ads".split(); b = "Thank you for calling Example Office this is Mark".split()
        ws = [{"w": w, "s": i * 0.3, "e": i * 0.3 + 0.2} for i, w in enumerate(a)]
        ws += [{"w": w, "s": 10 + i * 0.3, "e": 10 + i * 0.3 + 0.2} for i, w in enumerate(b)]
        chs = [0] * len(a) + [1] * len(b)
        ch, src, sc = toneextras.detect_agent_channel(ws, chs, "Sam Miller", 0)     # Mark is not on the roster
        self.assertEqual((ch, src), (1, "heuristic_lsa"))
        ch, src, _ = toneextras.detect_agent_channel(ws, [1 - c for c in chs], "Sam Miller", 1)
        self.assertEqual((ch, src), (0, "heuristic_lsa"))

    def test_lsa_announcement_variants(self):
        import toneextras
        for text in ("Call us from Google Local Services Ads", "Call from Google Local Services Ads", "Google Local Services Ads"):
            a = text.split()
            ws = [{"w": w, "s": 1 + i * 0.3, "e": 1 + i * 0.3 + 0.2} for i, w in enumerate(a)]
            ch, src, _ = toneextras.detect_agent_channel(ws, [0] * len(a), "Sam Miller", 0)
            self.assertEqual((ch, src), (1, "heuristic_lsa"), text)

    def test_late_google_mention_is_not_lsa_announcement(self):
        import toneextras
        a = "I found you on Google Local Services Ads".split()
        ws = [{"w": w, "s": 40 + i * 0.3, "e": 40 + i * 0.3 + 0.2} for i, w in enumerate(a)]
        ch, src, _ = toneextras.detect_agent_channel(ws, [0] * len(a), "Sam Miller", 0)
        self.assertEqual((ch, src), (0, "settings"))       # late mention must not trigger the LSA channel rule

    def test_pure_ivr_still_scores_against_its_channel(self):
        import toneextras
        t = "Thank you for calling Acme press 1 for sales".split(); u = "Hi I need help with my bill".split()
        ws = [{"w": w, "s": i * 0.3, "e": i * 0.3 + 0.2} for i, w in enumerate(t)] + [{"w": w, "s": 10 + i * 0.3, "e": 10 + i * 0.3 + 0.2} for i, w in enumerate(u)]
        chs = [0] * len(t) + [1] * len(u)
        self.assertEqual(toneextras.detect_agent_channel(ws, chs, None, 0)[:2], (1, "heuristic"))
        self.assertIsNone(toneextras._self_intro("this is the"))
        self.assertIsNone(toneextras._self_intro("I'm sorry"))
        self.assertEqual(toneextras._self_intro("Hi, my name is Mark speaking"), "mark")

    def test_lsa_forces_channel_over_llm_but_not_manual(self):
        ws = [{"w": w, "s": i * 0.3, "e": i * 0.3 + 0.2, "spk": 0} for i, w in enumerate("Call from Google Local Services Ads".split())]
        ws += [{"w": w, "s": 10 + i * 0.3, "e": 10 + i * 0.3 + 0.2, "spk": 0} for i, w in enumerate("Thank you for calling Example this is Mark".split())]
        en = {"step": 0.1, "ch": [[-20] * 20 + [-90] * 200, [-90] * 100 + [-20] * 60 + [-90] * 60]}
        QN = {"name": "q", "questions": [{"id": "a", "text": "t", "type": "yes_no", "weight": 1}]}
        tr = {"words": ws, "speaker_map": {}, "text": " ".join(w["w"] for w in ws)}
        seen = []
        def chat(k, body):
            seen.append("[Speaker" in body["messages"][-1]["content"] or "[Agent]" in body["messages"][-1]["content"])
            c = {"summary": "s", "topic": "t", "resolved": "yes", "issues": [], "action_items": [], "outcomes": [],
                 "answers": [{"id": "a", "applicable": True, "answer": 1, "evidence": [], "reason": "r"}], "agent_channel": 0}
            return {"choices": [{"message": {"content": json.dumps(c)}}], "usage": {"prompt_tokens": 1, "completion_tokens": 1, "cost": 0.001}}
        res, flags, total, usage = score.score_call({"duration_s": 20}, tr, QN, "m", "k", chat, en, 0, "Sam Miller")
        self.assertEqual(res["_agent"], {"channel": 1, "source": "heuristic_lsa"})
        self.assertIn("agent_channel_lsa_forced", [f["type"] for f in flags]); self.assertEqual(len(seen), 2)
        man = dict(tr, agent_channel=0, agent_channel_source="manual")       # manual channel is never overridden
        res, flags, _, _ = score.score_call({"duration_s": 20}, man, QN, "m", "k", chat, en, 0, "Sam Miller")
        self.assertEqual(res["_agent"], {"channel": 0, "source": "manual"})
        self.assertNotIn("agent_channel_lsa_forced", [f["type"] for f in flags])

    def test_prompts_mention_lsa(self):
        self.assertIn("Google Local Services", score.CHANNEL_PROMPT); self.assertIn("Google Local Services", score.ARBITER_SYSTEM)


class UnderstandingRescoreTests(unittest.TestCase):
    ITEMS = [{"item_key": "a", "points": 100.0, "weight": 1.0, "applicable": True},
             {"item_key": "understanding", "points": 100.0, "weight": 1.5, "applicable": True},
             {"item_key": "c", "points": None, "weight": 1.0, "applicable": False}]
    NEW = {"applicable": True, "answer": 3, "evidence": ["i see"], "reason": "r"}

    def test_anchors_in_prompts(self):
        import rescore_understanding as ru
        QN = {"name": "q", "questions": [{"id": "u", "text": "t", "type": "scale_1_5", "weight": 1.5}]}
        sysm = score.build_body("m", QN, "x")["messages"][0]["content"]
        for s in ("4 = good service: listens without interrupting", "5 = strong service", "3 = polite but passive", "Most competent calls are 4 or 5"):
            self.assertIn(s, sysm)
        self.assertNotIn("Do not give 4 or 5 for plain politeness", sysm)
        b = ru.build_body("m", {"id": "understanding", "text": "T"}, "[Agent] hi", "Sam")
        self.assertIn("4 = good service", b["messages"][0]["content"]); self.assertTrue(b["response_format"]["json_schema"]["strict"])

    def test_parse_answer(self):
        import rescore_understanding as ru
        ok = ru.parse_answer({"applicable": True, "answer": 4, "evidence": [" hi "], "reason": "r"})
        self.assertEqual((ok["answer"], ok["evidence"]), (4, ["hi"]))
        self.assertEqual(ru.parse_answer({"applicable": False, "answer": 3, "evidence": [], "reason": ""})["answer"], 0)
        for bad in (None, {"applicable": True, "answer": 0, "evidence": []}, {"applicable": True, "answer": 6, "evidence": []},
                    {"applicable": True, "answer": 3.5, "evidence": []}, {"applicable": True, "answer": 3, "evidence": "x"}, {"answer": 3}):
            self.assertIsNone(ru.parse_answer(bad))

    def test_replace_only_understanding(self):
        import rescore_understanding as ru
        old = {"summary": "s", "answers": [{"id": "a", "answer": 1, "applicable": True, "evidence": ["x"], "reason": "r"},
                                            {"id": "understanding", "answer": 5, "applicable": True, "evidence": ["y"], "reason": "old"}]}
        res = ru.replace_understanding_result(old, self.NEW)
        self.assertEqual(res["answers"][0], old["answers"][0]); self.assertEqual(res["summary"], "s")
        self.assertEqual(res["answers"][1], {"id": "understanding", "answer": 3, "applicable": True, "evidence": ["i see"], "reason": "r"})
        self.assertEqual(old["answers"][1]["answer"], 5)            # input not mutated

    def test_total_from_stored_items(self):
        import rescore_understanding as ru, grading
        f = ru.new_item(self.NEW, [{"w": "i", "s": 1.0}, {"w": "see", "s": 1.5}])
        self.assertEqual((f["points"], f["evidence_t"]), (50.0, 1.0))
        self.assertEqual(ru.compute_total(self.ITEMS, f), round((100 * 1 + 50 * 1.5) / 2.5, 1))   # N/A item stays out
        self.assertEqual(grading.grade_for(ru.compute_total(self.ITEMS, f)), "C")

    def test_flags_replaced_for_this_question_only(self):
        import rescore_understanding as ru
        old = [{"type": "ungrounded_quote", "question": "understanding", "quote": "z"}, {"type": "ungrounded_quote", "question": "a", "quote": "q"}]
        f = ru.update_flags(old, self.NEW, "well i see what you mean")
        self.assertEqual(f, [old[1]])
        f = ru.update_flags(old, dict(self.NEW, evidence=["nope"]), "well i see")
        self.assertEqual([x["question"] for x in f], ["a", "understanding"])

    def test_skip_na_and_resume(self):
        import rescore_understanding as ru, grading
        qn = {"name": "q", "questions": [{"id": "understanding", "text": "t", "type": "scale_1_5", "weight": 1.5}]}
        q = qn["questions"][0]; rv = grading.rubric_version(qn)
        self.assertIsNone(ru.skip_reason({"rubric_version": "old"}, {"applicable": True}, q, qn))
        self.assertEqual(ru.skip_reason({"rubric_version": "old"}, {"applicable": False}, q, qn), "na")
        self.assertEqual(ru.skip_reason({"rubric_version": "old"}, None, q, qn), "na")
        self.assertEqual(ru.skip_reason({"rubric_version": rv}, {"applicable": True}, q, qn), "already")
        self.assertEqual(ru.skip_reason({"rubric_version": "old"}, {"applicable": True}, None, qn), "na")

    def test_ask_retries_once(self):
        import rescore_understanding as ru
        n = []
        def chat(k, body):
            n.append(1)
            c = "garbage" if len(n) == 1 else json.dumps({"applicable": True, "answer": 4, "evidence": ["hi"], "reason": "r"})
            return {"choices": [{"message": {"content": c}}], "usage": {"cost": 0.001}}
        new, usage = ru.ask("m", "k", {"id": "understanding"}, "t", None, chat)
        self.assertEqual((new["answer"], len(n)), (4, 2)); self.assertAlmostEqual(usage["cost"], 0.002)
        new, _ = ru.ask("m", "k", {"id": "understanding"}, "t", None, lambda k, b: (_ for _ in ()).throw(RuntimeError("x")))
        self.assertIsNone(new)

class SpeakerTests(unittest.TestCase):
    import speakers as sp
    def W(self):
        ws = []
        def add(spk, text, s, r, c):
            for i, t in enumerate(text.split()):
                ws.append({"spk": spk, "w": t, "s": s + i * 0.5, "e": s + i * 0.5 + 0.4, "r": r, "c": c})
        add(0, "Thank you for calling Acme this is Dana", 0, "agent", 0)
        add(1, "Hi my name is Bob Smith", 10, "customer", 1)
        add(2, "We have Alex with us", 20, "customer", 1)
        return ws

    def test_stats(self):
        st = {x["speaker_key"]: x for x in self.sp.speaker_stats(self.W(), {"0": "agent"})}
        self.assertEqual(list(st), ["0", "1", "2"])
        self.assertEqual((st["0"]["word_count"], st["0"]["side"], st["0"]["channel"], st["0"]["first_ts"]), (8, "agent", 0, 0.0))
        self.assertEqual((st["1"]["side"], st["2"]["side"], st["1"]["seconds"]), ("customer", "customer", 2.4))
        self.assertEqual(self.sp.speaker_stats([{"spk": 3, "w": "x", "s": 1, "e": 2}], {"3": "ivr"})[0]["side"], "ivr")

    def test_build_transcript(self):
        t = self.sp.build_transcript(self.W())
        self.assertEqual(t.splitlines()[0], "[0:00] spk0: Thank you for calling Acme this is Dana")
        self.assertEqual(t.splitlines()[1], "[0:10] spk1: Hi my name is Bob Smith")
        big = [{"spk": 0, "w": "word%d" % i, "s": i, "e": i + 1} for i in range(5000)]
        b = self.sp.build_transcript(big, max_chars=2000, gap=1.5, max_line=50)
        self.assertLess(len(b), 2200); self.assertIn("omitted", b); self.assertIn("word0", b); self.assertIn("word4999", b)

    def P(self, **kw):
        d = {"speaker": "spk1", "name": "Bob Smith", "source": "self_intro", "confidence": 0.9, "evidence": "my name is Bob Smith", "evidence_ts": 99}
        d.update(kw); return {"people": [d]}

    def test_validate_ok_and_ts_from_words(self):
        r = self.sp.validate(self.P(confidence=3), {"0", "1", "2"}, self.W())
        self.assertEqual(r["1"]["name"], "Bob Smith")
        self.assertEqual((r["1"]["confidence"], r["1"]["evidence_ts"]), (1.0, 10.5))      # clamped; ts from word timings, not the AI's 99

    def test_validate_ts_fallback(self):
        r = self.sp.validate(self.P(evidence="Hi my name is Bob Smith", evidence_ts=12.0), {"1"}, self.W())
        self.assertEqual(r["1"]["evidence_ts"], 10.0)

    def test_validate_rejects(self):
        K = {"0", "1", "2"}
        for bad in (self.P(name="Alice"), self.P(speaker="spk9"), self.P(name="Agent"), self.P(name=""), self.P(confidence=0.3),
                    self.P(evidence="my name is Alice Jones"), self.P(source="guess"), self.P(name="Customer", evidence="Hi my name is")):
            self.assertEqual(self.sp.validate(bad, K, self.W()), {}, bad)
        with self.assertRaises(ValueError):
            self.sp.validate({}, K, self.W())

    def test_validate_one_name_per_speaker(self):
        p = self.P(); p["people"].append(dict(p["people"][0], name="Dana", evidence="this is Dana"))
        self.assertEqual(self.sp.validate(p, {"1"}, self.W())["1"]["name"], "Bob Smith")

    def test_process_call_failure_saves_unnamed(self):
        saved = []
        sp = self.sp
        orig = (sp.save_speakers, sp._existing_names, sp.q, sp.record_usage)
        sp.save_speakers = lambda conn, call, stats, names: saved.append((len(stats), dict(names)))
        sp._existing_names = lambda conn, call: {}
        sp.q = lambda *a, **k: []
        sp.record_usage = lambda *a, **k: None
        def boom(key, body):
            raise RuntimeError("down")
        try:
            call = {"uuid": "c1", "domain_uuid": "d1"}
            r = sp.process_call(None, call, {"score_model_primary": "m"}, "k", tr={"words": self.W(), "speaker_map": {}}, chat_fn=boom)
            self.assertTrue(r["failed"]); self.assertEqual(saved, [(3, {})])
            saved.clear()
            r = sp.process_call(None, call, {"score_model_primary": "m"}, None, tr={"words": self.W()}, chat_fn=boom)       # no key: base rows only
            self.assertEqual((r["speakers"], r["named"], saved), (3, 0, [(3, {})]))
            saved.clear()
            ok = lambda key, body: {"choices": [{"message": {"content": json.dumps(self.P())}}], "usage": {"cost": 0.01}}
            r = sp.process_call(None, call, {"score_model_primary": "m"}, "k", tr={"words": self.W()}, chat_fn=ok)
            self.assertEqual((r["named"], len(saved), list(saved[-1][1])), (1, 2, ["1"]))
            self.assertIsNone(sp.process_call(None, call, {}, "k", tr={"words": []}, chat_fn=ok))
        finally:
            sp.save_speakers, sp._existing_names, sp.q, sp.record_usage = orig

class WordScoreTests(unittest.TestCase):
    def setUp(self):
        import wordscore, grading
        self.ws, self.g = wordscore, grading

    @staticmethod
    def W(spec):
        """spec: [(word, start, role)] -> word dicts (0.4 s long)"""
        return [{"w": w, "s": s, "e": s + 0.4, "spk": 0 if r == "agent" else 1, "r": r} for w, s, r in spec]

    def rule(self, phrases, scope="agent", used=0, weight=1):
        return {"uuid": "r1", "phrases": phrases, "scope": scope, "used_points": used, "weight": weight}

    def ev(self, rule, words, smap=None):
        return self.ws.evaluate_rule(rule, words, smap or {})

    def test_token_boundary_and_case(self):
        w = self.W([("Unfortunately,", 12, "agent"), ("we", 13, "agent"), ("cannot", 14, "agent")])
        r = self.ev(self.rule(["unfortunately"]), w)
        self.assertTrue(r["used"]); self.assertEqual(r["hits"][0]["t"], 12); self.assertEqual(r["evidence"], 'Used "unfortunately" at 0:12')
        self.assertFalse(self.ev(self.rule(["fortunate"]), w)["used"])         # no substring match
        self.assertFalse(self.ev(self.rule(["unfortunate"]), w)["used"])

    def test_phrase_consecutive_and_gap(self):
        w = self.W([("thank", 0, "agent"), ("you", 0.5, "agent"), ("thank", 30, "agent"), ("so", 30.5, "agent"), ("you", 40, "agent")])
        self.assertEqual(self.ev(self.rule(["Thank you!"]), w)["hit_count"], 1)
        self.assertFalse(self.ev(self.rule(["thank so you"]), w)["used"])       # 9.1 s gap
        w2 = self.W([("thank", 0, "agent"), ("you", 1, "customer")])
        self.assertFalse(self.ev(self.rule(["thank you"], "both"), w2)["used"])  # crosses speaker

    def test_scope_and_ivr(self):
        w = self.W([("sorry", 1, "customer"), ("hello", 2, "agent"), ("sorry", 3, "ivr")])
        self.assertFalse(self.ev(self.rule(["sorry"], "agent"), w)["used"])
        self.assertTrue(self.ev(self.rule(["sorry"], "customer"), w)["used"])
        r = self.ev(self.rule(["sorry"], "both"), w)
        self.assertEqual(r["hit_count"], 1)                                      # ivr skipped
        self.assertEqual(r["hits"][0]["role"], "customer")

    def test_speaker_map_fallback_and_applicable(self):
        w = [{"w": "sorry", "s": 1, "spk": 0}, {"w": "ok", "s": 2, "spk": 1}]
        self.assertTrue(self.ev(self.rule(["sorry"]), w, {"0": "agent", "1": "customer"})["used"])
        r = self.ev(self.rule(["sorry"]), w, {})
        self.assertFalse(r["applicable"])                                        # no roles at all
        self.assertFalse(self.ev(self.rule(["sorry"]), [], {})["applicable"])
        only_cust = self.W([("hi", 0, "customer")])
        self.assertFalse(self.ev(self.rule(["x"], "agent"), only_cust)["applicable"])
        self.assertTrue(self.ev(self.rule(["x"], "customer"), only_cust)["applicable"])

    def test_multiple_hits_cap_and_points(self):
        w = self.W([("please", i * 2, "agent") for i in range(30)])
        r = self.ev(self.rule(["please"], used=20), w)
        self.assertEqual(r["hit_count"], 30); self.assertEqual(len(r["hits"]), 20)
        self.assertEqual(r["points"], 20.0)
        n = self.ev(self.rule(["absolutely"], used=20), w)
        self.assertFalse(n["used"]); self.assertEqual(n["points"], 80.0); self.assertEqual(n["evidence"], "Not used")
        self.assertEqual(self.ws.points_for(False, 0), 100.0); self.assertEqual(self.ws.points_for(True, 100), 100.0)

    def test_items_and_recompute(self):
        w = self.W([("hello", 0, "agent")])
        res = [self.ev(dict(self.rule(["hello"], used=100, weight=2), uuid="a"), w), self.ev(dict(self.rule(["nope"], used=0, weight=1), uuid="b"), w)]
        items = self.ws.to_items(res)
        self.assertEqual([i["item_key"] for i in items], ["word:a", "word:b"]); self.assertEqual([i["answer"] for i in items], [1, 0])
        existing = [{"points": 50.0, "weight": 1, "applicable": True}]
        # (50*1 + 100*2 + 100*1) / 4 = 87.5
        self.assertEqual(self.g.recompute(existing + [{"points": i["points"], "weight": i["weight"], "applicable": i["applicable"]} for i in items]), 87.5)
        na = self.ev(self.rule(["x"]), [])
        self.assertIsNone(self.ws.to_items([na])[0]["points"])

if __name__ == "__main__":
    unittest.main(verbosity=1)


class AgentLabel(unittest.TestCase):
    @staticmethod
    def W(agent, cust="", t0=1.0):
        out = [{"w": x, "r": "agent", "s": t0 + i * .2} for i, x in enumerate(agent.split())]
        return out + [{"w": x, "r": "customer", "s": t0 + 3 + i * .2} for i, x in enumerate(cust.split())]

    STAFF = ["Alex Morgan", "Sam Miller", "Jordan Lee", "Taylor", "Morgan Example"]

    def lab(self, a, c="", ext="Alex Morgan"):
        import agent_label
        return agent_label.agent_label(self.W(a, c), ext, self.STAFF)

    def test_unknown_spoken_is_neutral(self):
        r = self.lab("Hi, this is Kelly.", "Hey, Kelly. This is Steve from Example Company.")
        self.assertEqual((r["label"], r["source"], r["spoken"]), ("Agent", "neutral", "kelly"))

    def test_customer_intro_never_agent(self):
        r = self.lab("Thanks for calling.", "Hi this is Jordan")
        self.assertEqual((r["label"], r["source"]), ("Alex Morgan", "extension"))

    def test_other_staff(self):
        r = self.lab("Example Company, Sam speaking. This is Sam.")
        self.assertEqual((r["label"], r["source"]), ("Sam Miller", "spoken_known"))

    def test_ext_variant_and_initial(self):
        self.assertEqual(self.lab("Hi it's Lex here")["source"], "extension")
        self.assertEqual(self.lab("Hello, I'm A.")["label"], "Alex Morgan")

    def test_addressed_by_ext_name_keeps_ext(self):
        r = self.lab("This is Lee from Example Company.", "Hi, Alex. How are you")
        self.assertEqual((r["label"], r["source"], r["spoken"]), ("Alex Morgan", "extension", "lee"))

    def test_no_name_and_no_ext_name(self):
        self.assertEqual(self.lab("Thank you for calling, how can I help")["label"], "Alex Morgan")
        import agent_label
        self.assertEqual(agent_label.agent_label(self.W("how can I help"), "217", self.STAFF)["label"], "Agent")

    def test_stop_words(self):
        for s in ("I'm sorry", "I'm Good", "This is the", "It's Tuesday", "I am ready"):
            self.assertIsNone(__import__("agent_label").spoken_name(self.W(s)), s)


class DataMiningTests(unittest.TestCase):
    import data_mining as dm
    QS = [{"uuid": "aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa", "question": "Did the caller book?", "answers": ["Yes", "No", "Unclear"]},
          {"uuid": "bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb", "question": "Mood?", "answers": ["Happy", "Angry"]}]
    TEXT = "[Agent] thanks for calling how can I help [Customer] I want to book a visit"

    def reply(self, answers):
        return {"choices": [{"message": {"content": json.dumps({"answers": answers})}}], "usage": {"prompt_tokens": 10, "completion_tokens": 5, "cost": 0.01}}

    def good(self):
        return [{"question_uuid": self.QS[0]["uuid"], "answer": "yes", "evidence": ["I want to book a visit"], "reason": "asked"},
                {"question_uuid": self.QS[1]["uuid"].upper(), "answer": " ANGRY ", "evidence": ["made up quote"], "reason": "x"}]

    def test_validate_normalises_case_and_flags_ungrounded(self):
        rows, flags = self.dm.validate({"answers": self.good()}, self.QS, self.TEXT)
        self.assertEqual([r["answer"] for r in rows], ["Yes", "Angry"])
        self.assertEqual([f["type"] for f in flags], ["ungrounded_quote"])
        self.assertEqual(flags[0]["question"], self.QS[1]["uuid"])

    def test_validate_rejects_bad(self):
        a = self.good()
        for bad in ([a[0]],                                                   # missing question
                    [a[0], dict(a[1], answer="Meh")],                         # not allowed
                    [a[0], dict(a[1], evidence="quote")],                     # evidence not a list
                    [a[0], dict(a[1], answer=3)]):
            with self.assertRaises(ValueError):
                self.dm.validate({"answers": bad}, self.QS, self.TEXT)
        with self.assertRaises(ValueError):
            self.dm.validate([], self.QS)

    def test_validate_caps_quotes_and_first_answer_wins(self):
        a = self.good(); a[0]["evidence"] = ["a", "b", "c", "d"]
        rows, _ = self.dm.validate({"answers": a + [dict(a[0], answer="No")]}, self.QS)
        self.assertEqual((rows[0]["answer"], len(rows[0]["evidence"])), ("Yes", 3))

    def test_body_lists_all_questions(self):
        b = self.dm.build_body("m", self.QS, "T")
        user = b["messages"][1]["content"]
        for x in self.QS:
            self.assertIn(x["uuid"], user)
        self.assertIn("allowed_answers", user)
        self.assertTrue(b["response_format"]["json_schema"]["strict"])

    def test_ask_retries_once_then_succeeds(self):
        seq = [{"choices": [{"message": {"content": "not json"}}], "usage": {"cost": 0.01}}, self.reply(self.good())]
        calls = []
        rows, flags, usage, err = self.dm.ask("k", "m", self.QS, self.TEXT, lambda k, b: calls.append(1) or seq.pop(0))
        self.assertEqual((len(calls), err, len(rows)), (2, None, 2))
        self.assertAlmostEqual(usage["cost"], 0.02)

    def test_ask_fails_after_two_attempts(self):
        calls = []
        def boom(k, b):
            calls.append(1); raise RuntimeError("http 500")
        rows, flags, usage, err = self.dm.ask("k", "m", self.QS, self.TEXT, boom)
        self.assertIsNone(rows); self.assertEqual(len(calls), 2); self.assertIn("RuntimeError", err)
        rows, _, _, err = self.dm.ask("k", "m", self.QS, self.TEXT, lambda k, b: self.reply(self.good()[:1]))
        self.assertIsNone(rows); self.assertIn("missing question", err)

    def run_process(self, chat_fn, questions=None, call=None):
        dm, saved, executed = self.dm, [], []
        orig = (dm.questions_for, dm.save_answers, dm.record_usage, dm.q)
        dm.questions_for = lambda conn, d: self.QS if questions is None else questions
        dm.save_answers = lambda conn, c, rows, flags, model: saved.append(rows)
        dm.record_usage = lambda *a, **k: executed.append(a)
        dm.q = lambda *a, **k: []
        try:
            tr = {"words": [{"w": "hello", "s": 0, "e": 1, "spk": 0, "r": "agent"}, {"w": "book", "s": 1, "e": 2, "spk": 1, "r": "customer"}], "text": "hello book"}
            r = dm.process_call(None, call or {"uuid": "c1", "domain_uuid": "d1"}, {"score_model_primary": "m"}, "k", tr=tr, chat_fn=chat_fn)
        finally:
            dm.questions_for, dm.save_answers, dm.record_usage, dm.q = orig
        return r, saved, executed

    def test_no_questions_or_internal_returns_none(self):
        called = []
        r, saved, _ = self.run_process(lambda k, b: called.append(1), questions=[])
        self.assertEqual((r, saved, called), (None, [], []))
        r, saved, _ = self.run_process(lambda k, b: called.append(1), call={"uuid": "c1", "domain_uuid": "d1", "internal": True})
        self.assertEqual((r, saved, called), (None, [], []))

    def test_process_call_saves_and_records_usage(self):
        r, saved, usage = self.run_process(lambda k, b: self.reply(self.good()))
        self.assertEqual((r["answered"], len(saved), len(saved[0])), (2, 1, 2))
        self.assertEqual(usage[0][3], "data_mining")

    def test_process_call_failure_keeps_existing_answers(self):
        r, saved, usage = self.run_process(lambda k, b: self.reply([]))
        self.assertTrue(r["failed"]); self.assertEqual(saved, [])     # nothing deleted / written
        self.assertEqual(len(usage), 1)                                # cost still recorded

    def test_transcript_uses_roles_and_falls_back(self):
        t = self.dm.transcript_for({"words": [{"w": "hi", "s": 0, "spk": 0, "r": "agent"}, {"w": "yo", "s": 1, "spk": 1, "r": "customer"}], "text": "x"})
        self.assertEqual(t, "[Agent] hi \n[Customer] yo")
        self.assertEqual(self.dm.transcript_for({"words": [], "text": " plain "}), "plain")


class ExtMatch(unittest.TestCase):
    def test_match_extension(self):
        import agent_label
        ex = [("302", "Derek M"), ("301", "Matt S"), ("108", "Nicholas Wade"), ("101", "LMR Office"), ("110", "Sam A"), ("111", "Sam B")]
        m = agent_label.match_extension
        self.assertEqual(m("Derek", ex), "302")
        self.assertEqual(m("Derek Miller", ex), "302")
        self.assertIsNone(m("Derek Smith", ex))
        self.assertEqual(m("Nicholas Wade", ex), "108")
        self.assertIsNone(m("Sam", ex))                  # ambiguous
        self.assertEqual(m("Sam", ex, prefer="111"), "111")
        self.assertEqual(m("Sam Allen", ex), "110")
        self.assertIsNone(m("Zed", ex))
        self.assertIsNone(m("LMR", ex))
