"""Story 77: QA admin locked clause bot challenge repair (DEF-038).

Shape assertions tie code to contract (repo pattern; QA not executed).
Audit basis main 7f68e4e, QA 50896140964: 280/292, all 12 failures
support-ops-locked + console-errors + failed-requests in 4 views,
because navigating to wp-admin redirects to wp-login where the host
human challenge intercepts. No inbox data leaked.
"""
import json, pathlib, unittest
R = pathlib.Path(__file__).resolve().parents[1]
QA = (R / "qa-uiux/run.mjs").read_text()
STORY = (R / "stories/STORY-77-qa-admin-locked.md").read_text()
DEFECTS = json.loads((R / "policy/defects.json").read_text())
HELPER = QA.split("Story 77 (DEF-038)")[1].split("STORY 75/77")[0]
CLAUSE = QA.split("STORY 75/77")[1].split("STORY 80")[0]

class Story77(unittest.TestCase):
    def test_helper_redirect_to_same_origin_login_only(self):
        # Fetch with redirects off: wp-login/challenge page never loads.
        self.assertIn("ctx.request.get(BASE + path, { maxRedirects: 0", HELPER)
        self.assertIn("[301, 302, 303, 307, 308].includes(probe.status)", HELPER)
        # Location anchored to same-origin exact /wp-login.php path:
        # an external host or query-string mention never passes.
        self.assertIn("new URL(probe.location, BASE)", HELPER)
        self.assertIn("loc.origin === new URL(BASE).origin", HELPER)
        self.assertIn('loc.pathname === "/wp-login.php"', HELPER)
        self.assertNotIn("/wp-login\\.php/.test(probe.location)", HELPER)
        # Bare 403 (host/WAF block) is unknown and never passes.
        self.assertNotIn("probe.status === 403", HELPER)
        # No admin data in body; markers string or tolerant regex;
        # a 200 (challenge or leak) never passes.
        self.assertIn("m instanceof RegExp ? !m.test(probe.body) : !probe.body.includes(m)", HELPER)
        self.assertNotIn("status === 200", HELPER)
        self.assertNotIn("status < 400", HELPER)
        # Transient retry bounded like navigation; assertions never retry.
        self.assertIn("TRANSIENT.has(status)", HELPER)
        self.assertIn("attempt >= 3", HELPER)
    def test_support_clause_fetches_never_navigates(self):
        self.assertIn('rec("support-ops-locked"', CLAUSE)
        self.assertIn('adminLockedFetch("/wp-admin/admin.php?page=chilly-support-inbox")', CLAUSE)
        for marker in ("data-support-ops", r"""/name\s*=\s*["']ticket_id["']/""", "Support ticket:", "Contact:"):
            self.assertIn(marker, CLAUSE)
        for banned in ('go("/wp-admin', "page.goto", "page.click", "page.fill",
                       "request.post", "page.evaluate"):
            self.assertNotIn(banned, CLAUSE, banned)
    def test_no_qa_clause_navigates_to_wp_admin(self):
        # Future admin locked clauses (backup readiness, PR 116) must
        # reuse adminLockedFetch; navigating to wp-admin fails here.
        self.assertNotIn('go("/wp-admin', QA)
        self.assertNotIn("goto(BASE + \"/wp-admin", QA)
        self.assertIn("backup", HELPER.lower())
    def test_console_and_failed_requests_no_whitelist(self):
        self.assertIn('rec("console-errors", view.name, errors.length === 0', QA)
        self.assertIn('rec("failed-requests", view.name, failed.length === 0', QA)
        for banned in ("recaptcha", "challenges.cloudflare", "CONFIRMING YOU ARE HUMAN",
                       "whitelist", "allowlist"):
            self.assertNotIn(banned, QA.lower(), banned)
    def test_contract_and_defect(self):
        self.assertIn("DEF-038", STORY)
        self.assertIn("issue #117", STORY)
        self.assertIn("50896140964", STORY)
        self.assertIn("support-ops-locked", STORY)
        ids = [d["id"] for d in DEFECTS["defects"]]
        self.assertEqual(len(ids), len(set(ids)))
        self.assertEqual(ids, sorted(ids))  # append order, never exact tail
        i = ids.index("DEF-038")
        # DEF-037 is PR 116 (backup readiness); neighbour is 036 until
        # it lands, 037 after. Either order stays sorted and unique.
        self.assertIn(ids[i - 1], ("DEF-036", "DEF-037"))
        entry = DEFECTS["defects"][i]
        self.assertEqual(entry["test"], "tests/test_story77_qa_admin_locked.py")
        self.assertIn("support-ops-locked", entry["marker"])
if __name__ == "__main__":
    unittest.main()
