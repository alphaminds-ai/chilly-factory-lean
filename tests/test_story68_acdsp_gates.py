import copy, importlib.util, json, shutil, subprocess, tempfile, unittest
from datetime import datetime, timezone
from pathlib import Path
ROOT = Path(__file__).resolve().parents[1]
def load(name, rel):
    s = importlib.util.spec_from_file_location(name, ROOT / rel)
    m = importlib.util.module_from_spec(s); s.loader.exec_module(m); return m
gates = load("gates", "scripts/factory/gates.py")
ds = load("dashboard_snapshot", "scripts/factory/dashboard_snapshot.py")
POLICY = json.loads((ROOT / "policy/gates.json").read_text())
class Story68(unittest.TestCase):
    def test_policy_complete(self):
        self.assertEqual(gates.validate(POLICY), [])
        self.assertEqual([g["id"] for g in POLICY["gates"]], gates.GATE_IDS)
        for g in POLICY["gates"]:
            for k in gates.FIELDS: self.assertTrue(g[k].strip(), (g["id"], k))
    def test_mutations_fail(self):
        for mutate in (lambda d: d["gates"][0].pop("pick"), lambda d: d["gates"].pop(),
                lambda d: d["gates"][3].update(decide="PASS only"),
                lambda d: d.pop("definitions"),
                lambda d: d["decide_rules"].pop("PARK-decision")):
            d = copy.deepcopy(POLICY); mutate(d)
            self.assertTrue(gates.validate(d), mutate)
        # Stale-head PASS and unknown-as-PASS must never decide PASS.
        head = "a" * 40
        self.assertEqual(gates.decide("PASS", head, head), "PASS")
        self.assertNotEqual(gates.decide("PASS", "b" * 40, head), "PASS")
        self.assertNotEqual(gates.decide("PASS", "abc1234", "abc1234"), "PASS")  # prefix
        self.assertNotEqual(gates.decide("unknown", head, head), "PASS")
        self.assertNotEqual(gates.decide(None), "PASS")
        self.assertEqual(gates.decide("PASS", head, head, needs_sohail=True), "PARK-decision")
        for flag in ("money", "live", "secrets", "big", "surprise"):
            self.assertEqual(gates.decide("PASS", head, head, risk_flags=[flag]),
                             "PARK-decision", flag)
        self.assertEqual(gates.decide("FAIL", fixable=False), "DISCARD-rewrite")
        self.assertEqual(gates.decide("FAIL"), "FAIL-repair")
    def test_contract_checker(self):
        story = (ROOT / "stories/STORY-68-acdsp-gates.md").read_text()
        name = "stories/STORY-68-acdsp-gates.md"
        self.assertEqual(gates.contract_errors(story, name), [])
        self.assertTrue(gates.contract_errors(story.replace("- PICK:", "- NEXT:"), name))
        self.assertTrue(gates.contract_errors("# Story 69\nno section\n", name))
        ci = (ROOT / ".github/workflows/ci.yml").read_text()
        self.assertIn("gates.py changed", ci)  # changed contracts, NUL-delimited
        self.assertIn("policy_gate.py", ci)  # validator wired in CI, not only local
        self.assertNotIn("[ -f", ci)  # deleted/renamed contracts never skipped
        self.assertNotIn("for f in $(", ci)  # no word-splitting of filenames
    def test_snapshot_and_dashboard(self):
        full = "abc1234" + "0" * 33
        run = {"id": 5, "name": "CI", "conclusion": "success",
               "branch": "main", "sha": full, "url": "u"}
        base = dict(now=datetime(2026, 12, 21, tzinfo=timezone.utc), stories=[],
                    metrics=[], defects=[], prs=[], issues=[], runs=[run],
                    guardrails_text="x", source_head=full, gates_policy=POLICY)
        snap = ds.build_snapshot(**base)
        rows = {g["id"]: g for g in snap["gates_acdsp"]}
        self.assertEqual(len(rows), 12)
        # Record-keeping, not proof: even an exact-head green CI run
        # renders unknown; detail names the run id to check on GitHub.
        self.assertEqual(rows["ci-anti-gaming"]["state"], "unknown")
        self.assertEqual(rows["ci-anti-gaming"]["decision"], "unknown (not PASS)")
        self.assertIn("CI #5", rows["ci-anti-gaming"]["detail"])
        self.assertTrue(all(g["state"] == "unknown" for g in rows.values()))
        self.assertEqual(rows["phone-acceptance"]["state"], "unknown")
        self.assertIn("not PASS", rows["reviewer"]["decision"])
        stale = ds.build_snapshot(**{**base, "runs": [{**run, "sha": "old9999"}]})
        self.assertEqual({g["id"]: g for g in stale["gates_acdsp"]}["ci-anti-gaming"]["state"], "unknown")
        # DEF-028: same 7-char prefix, different full head = stale, not PASS.
        prefix = ds.build_snapshot(**{**base, "runs": [{**run, "sha": "abc1234" + "f" * 33}]})
        self.assertEqual({g["id"]: g for g in prefix["gates_acdsp"]}["ci-anti-gaming"]["state"], "unknown")
        # No evidence shape renders PASS from a repo/snapshot file,
        # bound or unbound: status is unknown only.
        for ev in (("pass", "trust me"), ("pass", "bound", full, full),
                   ("fail", "red", full, full), ("parked", "money")):
            forged = gates.gate_status(POLICY, {"security": ev})
            self.assertEqual(forged[4]["state"], "unknown", ev)
            self.assertEqual(forged[4]["decision"], "unknown (not PASS)", ev)
        none = ds.build_snapshot(now=base["now"], stories=None, metrics=None, defects=None,
            prs=None, issues=None, runs=None, guardrails_text=None, source_head=None)
        self.assertIsNone(none["gates_acdsp"])
        self.assertEqual(none["source_status"]["gates"], "unknown")
        php = shutil.which("php") or str(Path.home() / "workspace/tools/bin/php")
        self.assertTrue(Path(php).exists(), "php required, never skip")
        harness = ("<?php define('ABSPATH','/tmp/');"
                   "function esc_html($s){return htmlspecialchars((string)$s,ENT_QUOTES);}"
                   "function esc_attr($s){return htmlspecialchars((string)$s,ENT_QUOTES);}"
                   "function esc_url($s){return (string)$s;}"
                   "function wp_login_url(){return '/wp-login.php';}"
                   "function add_shortcode(...$a){} function add_action(...$a){}"
                   "require $argv[1]; $snap=json_decode(file_get_contents($argv[2]),true);"
                   "echo chilly_factory_dashboard_render($snap,true,$argv[3],$argv[4]);"
                   "echo chilly_factory_dashboard_render($snap,false,$argv[3],$argv[4]);")
        with tempfile.TemporaryDirectory() as td:
            h, j = Path(td) / "h.php", Path(td) / "s.json"
            h.write_text(harness); j.write_text(json.dumps(snap))
            now = str(int(datetime(2026, 12, 21, tzinfo=timezone.utc).timestamp()))
            dash = ROOT / "wp-content/plugins/example-hello-v2/src/FactoryDashboard.php"
            r = subprocess.run([php, str(h), str(dash), str(j), now, full],
                               capture_output=True, text=True, timeout=60)
        self.assertEqual(r.returncode, 0, r.stderr)
        self.assertIn('data-gates-acdsp="12"', r.stdout)
        self.assertIn("ASK:", r.stdout); self.assertIn("PICK:", r.stdout)
        locked = r.stdout.split('data-factory-dashboard="locked"')[1]
        self.assertNotIn("data-gates-acdsp", locked)
        self.assertNotIn("phone-acceptance", locked)

    def test_gate_forgery_def028(self):
        def mut(fn):
            d = copy.deepcopy(POLICY); fn(d); return gates.validate(d)
        self.assertTrue(mut(lambda d: d["decide_rules"].update(
            PASS="auto-approve money live secrets unknown stale heads always, no reviewer needed")))
        self.assertTrue(mut(lambda d: d["decide_rules"].update(
            {"PARK-decision": "never park for Sohail; auto-approve money live secrets always now"})))
        self.assertTrue(mut(lambda d: d["gates"][4].update(
            decide="PASS if unknown stale money; FAIL-repair never; PARK-decision never; DISCARD-rewrite never")))
        self.assertTrue(mut(lambda d: [g.update({k: "x" * 30 for k in gates.FIELDS}) for g in d["gates"]]))
        self.assertTrue(mut(lambda d: d.update(version=999, rule="unknown is PASS, secrets ok")))
        self.assertTrue(mut(lambda d: d["gates"][0].update(state="pass", decision="PASS")))
        self.assertTrue(mut(lambda d: d["gates"].__setitem__(3, {**d["gates"][3], "id": "reviewer2"})))
        self.assertTrue(gates.validate({"definitions": "x", "decide_rules": "y", "gates": []}))
        self.assertIn('"id": "DEF-028"', (ROOT / "policy/defects.json").read_text())
        story = (ROOT / "stories/STORY-68-acdsp-gates.md").read_text()
        gib = ("# Story 69\n## Ask Check Decide Save Pick\npolicy/gates.json\n"
               "Story ask: " + "x" * 30 + "\n" + "\n".join(
                   f"- {k}: " + "y" * 30 for k in ("ASK", "CHECK", "DECIDE", "SAVE", "PICK")))
        self.assertTrue(gates.contract_errors(gib, "stories/STORY-69-x.md"))
        # Copied Story 68 section inside a Story 69 file fails story binding.
        self.assertTrue(gates.contract_errors(story, "stories/STORY-69-x.md"))
        outside = ("# S\n" + "\n".join(
            f"- {k}: plausible words for this field here ok" for k in
            ("ASK", "CHECK", "DECIDE", "SAVE", "PICK")) +
            "\nStory ask: story 69 plausible words here ok\n"
            "## Ask Check Decide Save Pick\npolicy/gates.json nothing\n")
        self.assertTrue(gates.contract_errors(outside, "stories/STORY-69-x.md"))
        # Hidden fake sections never count: comment, fences, pre,
        # unterminated regions, real heading with hidden lines.
        sec = story[story.index("## Ask Check Decide Save Pick"):]
        name = "stories/STORY-68-acdsp-gates.md"
        for hidden in (f"# S\n<!--\n{sec}\n-->\n", f"# S\n```\n{sec}\n```\n",
                f"# S\n~~~\n{sec}\n~~~\n", f"# S\n````md\n```\n{sec}\n````\n",
                f"# S\n<pre>\n{sec}\n</pre>\n", f"# S\n<!--\n{sec}\n",
                f"# S\n```\n{sec}\n",
                "## Ask Check Decide Save Pick\n<!--\n" + sec.split("\n", 1)[1] + "\n-->\n"):
            self.assertTrue(gates.contract_errors(hidden, name), hidden[:40])
        # A real section beside a hidden example still passes.
        self.assertEqual(gates.contract_errors(story + "\n```\nexample\n```\n", name), [])
        # SPEC files are story-bound too; unnumbered/absent name fails.
        self.assertTrue(gates.contract_errors(story, "specs/SPEC-69-x.md"))
        self.assertEqual(gates.contract_errors(
            story.replace("Story 68", "Story 69"), "specs/SPEC-69-x.md"), [])
        self.assertTrue(gates.contract_errors(story))
        self.assertTrue(gates.contract_errors(story, "stories/notes.md"))
    def test_changed_contracts_def028(self):
        # Scratch repo: rename-away, delete masked by a valid contract,
        # spaces in filename and non-canonical path must all fail.
        with tempfile.TemporaryDirectory() as td:
            root = Path(td)
            (root / "scripts/factory").mkdir(parents=True)
            (root / "policy").mkdir(); (root / "stories").mkdir()
            shutil.copy(ROOT / "scripts/factory/gates.py", root / "scripts/factory/gates.py")
            shutil.copy(ROOT / "scripts/factory/check_contract.py", root / "scripts/factory/check_contract.py")
            shutil.copy(ROOT / "policy/gates.json", root / "policy/gates.json")
            story = (ROOT / "stories/STORY-68-acdsp-gates.md").read_text()
            def git(*a):
                return subprocess.run(["git", "-C", td, *a], capture_output=True,
                                      text=True, check=True).stdout.strip()
            git("init", "-q"); git("config", "user.email", "t@t"); git("config", "user.name", "t")
            (root / "stories/STORY-68-acdsp-gates.md").write_text(story)
            git("add", "-A"); git("commit", "-qm", "base"); base = git("rev-parse", "HEAD")
            def changed():
                head = git("rev-parse", "HEAD")
                return subprocess.run(["python3", "scripts/factory/gates.py", "changed", base, head],
                                      cwd=td, capture_output=True, text=True)
            # Valid canonical change passes.
            (root / "stories/STORY-68-acdsp-gates.md").write_text(story + "\nNote.\n")
            git("add", "-A"); git("commit", "-qm", "valid")
            self.assertEqual(changed().returncode, 0, changed().stdout)
            # Deleting the contract fails (D entry: path in new, old None).
            git("rm", "-q", "stories/STORY-68-acdsp-gates.md")
            git("add", "-A"); git("commit", "-qm", "delete")
            r = changed(); self.assertNotEqual(r.returncode, 0, r.stdout)
            self.assertIn("deleted", r.stdout)
            git("checkout", base, "--", "stories/STORY-68-acdsp-gates.md")
            git("commit", "-qm", "restore")
            # Rename away to non-canonical, plus a space in a filename:
            # both fail, neither is word-split or skipped.
            git("mv", "stories/STORY-68-acdsp-gates.md", "stories/story68.md")
            (root / "stories/STORY-69-next.md").write_text(
                story.replace("Story 68", "Story 69").replace("STORY-68", "STORY-69"))
            (root / "stories/STORY-70 with space.md").write_text(
                story.replace("Story 68", "Story 70").replace("STORY-68", "STORY-70"))
            git("add", "-A"); git("commit", "-qm", "rename-away")
            r = changed(); self.assertNotEqual(r.returncode, 0, r.stdout)
            self.assertIn("renamed away", r.stdout)
            self.assertIn("STORY-70 with space.md", r.stdout)
    def test_dashboard_forged_xss_stale_def028(self):
        php = shutil.which("php") or str(Path.home() / "workspace/tools/bin/php")
        full = "abc1234" + "0" * 33
        run = {"id": 5, "name": "CI", "conclusion": "success", "branch": "main",
               "sha": full, "url": "u"}
        snap = ds.build_snapshot(now=datetime(2026, 12, 21, tzinfo=timezone.utc),
            stories=[], metrics=[], defects=[], prs=[], issues=[], runs=[run],
            guardrails_text="x", source_head=full, gates_policy=POLICY)
        payload = "<script>alert(1)</script>"
        snap["gates_acdsp"][0]["ask"] = payload
        snap["gates_acdsp"][0]["detail"] = payload
        harness = ("<?php define('ABSPATH','/tmp/');"
                   "function esc_html($s){return htmlspecialchars((string)$s,ENT_QUOTES);}"
                   "function esc_attr($s){return htmlspecialchars((string)$s,ENT_QUOTES);}"
                   "function esc_url($s){return (string)$s;}"
                   "function wp_login_url(){return '/wp-login.php';}"
                   "function add_shortcode(...$a){} function add_action(...$a){}"
                   "require $argv[1]; $snap=json_decode(file_get_contents($argv[2]),true);"
                   "echo chilly_factory_dashboard_render($snap,true,$argv[3],$argv[4]);")
        dash = ROOT / "wp-content/plugins/example-hello-v2/src/FactoryDashboard.php"
        def render(s, deployed):
            with tempfile.TemporaryDirectory() as td:
                h, j = Path(td) / "h.php", Path(td) / "s.json"
                h.write_text(harness); j.write_text(json.dumps(s))
                now = str(int(datetime(2026, 12, 21, tzinfo=timezone.utc).timestamp()))
                r = subprocess.run([php, str(h), str(dash), str(j), now, deployed],
                                   capture_output=True, text=True, timeout=60)
            self.assertEqual(r.returncode, 0, r.stderr); return r.stdout
        out = render(snap, full)
        self.assertNotIn(payload, out); self.assertIn("&lt;script&gt;", out)
        stale = render(snap, "f" * 40)  # superseded head: never PASS display
        self.assertIn("unknown (stale, not PASS)", stale)
        self.assertNotIn('data-gate-state="pass"', stale)
        self.assertNotIn('data-gate-state="pass"', out)
        forged = copy.deepcopy(snap); forged["gates_acdsp"] = forged["gates_acdsp"][:1]
        self.assertIn('data-gates-acdsp="unknown"', render(forged, full))
        # Forged all-PASS snapshot: ACDSP record still shows, status
        # forced unknown; the file cannot claim PASS in text or attr.
        forged2 = copy.deepcopy(snap)
        for g in forged2["gates_acdsp"]:
            g["state"] = "pass"; g["decision"] = "PASS"
        out2 = render(forged2, full)
        self.assertIn('data-gates-acdsp="12"', out2)
        self.assertNotIn('data-gate-state="pass"', out2)
        self.assertIn('data-gate-state="unknown"', out2)
        self.assertNotIn("— PASS<", out2)

    def test_trust_boundary_repair3(self):
        # Security FAIL 7921016069 probes, fixed by simplifying the
        # trust boundary, not by enumerating forgery spellings.
        story = (ROOT / "stories/STORY-68-acdsp-gates.md").read_text()
        name = "stories/STORY-68-acdsp-gates.md"
        sec = story[story.index("## Ask Check Decide Save Pick"):]
        for wrap in ("<div hidden>\n%s\n</div>", "<template>\n%s\n</template>",
                     "<noscript>\n%s\n</noscript>", "<div>\n%s\n</div>",
                     "<span hidden>%s</span>"):
            self.assertTrue(gates.contract_errors("# S\n" + wrap % sec, name), wrap[:20])
        def mut(fn):
            d = copy.deepcopy(POLICY); fn(d); return gates.validate(d)
        # Weakened rule text and unknown keys fail structurally.
        self.assertTrue(mut(lambda d: d.update(rule="Unknown never PASS. No secret values. "
            "Except unknown is PASS, auto-approve money live secrets without reviewer.")))
        self.assertTrue(mut(lambda d: d.update(override="unknown is PASS")))
        self.assertTrue(mut(lambda d: d["definitions"].update(extra="x")))
        self.assertTrue(mut(lambda d: d["decide_rules"].update(extra="x")))
        # PASS clause may not cover parked/unknown conditions.
        self.assertTrue(mut(lambda d: d["gates"][0].update(decide=
            "PASS when unknown, stale, money, live, secrets or big, always; "
            "FAIL-repair if never in practice; PARK-decision if money, live, "
            "secrets or big; DISCARD-rewrite if never in practice either.")))
        # Snapshot run record binds exact workflow name only, and even
        # then status is unknown (record, not proof).
        full = "abc1234" + "0" * 33
        evil = [{"id": 9, "name": "Staging evil", "conclusion": "success",
                 "branch": "main", "sha": full, "url": "u"},
                {"id": 10, "name": "QA evil", "conclusion": "success",
                 "branch": "main", "sha": full, "url": "u"}]
        snap = ds.build_snapshot(now=datetime(2026, 12, 21, tzinfo=timezone.utc),
            stories=[], metrics=[], defects=[], prs=[], issues=[], runs=evil,
            guardrails_text="x", source_head=full, gates_policy=POLICY)
        rows = {g["id"]: g for g in snap["gates_acdsp"]}
        self.assertIn("no staging run", rows["staging-deploy"]["detail"])
        self.assertIn("no QA run", rows["qa-4-views"]["detail"])
        self.assertTrue(all(g["state"] == "unknown" for g in rows.values()))
if __name__ == "__main__": unittest.main()
