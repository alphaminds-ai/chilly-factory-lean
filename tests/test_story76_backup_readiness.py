"""Story 76: backup restore readiness admin view (DEF-037).

Shape assertions tie code to contract (repo pattern; PHP not executed).
Audit basis main 7f68e4e: no backup/restore/export code or docs, no
recorded last-backup time, catalogue live counts already exist.
"""
import json, pathlib, unittest
R = pathlib.Path(__file__).resolve().parents[1]
P = (R / "wp-content/plugins/example-hello-v2/example-hello-v2.php").read_text()
QA = (R / "qa-uiux/run.mjs").read_text()
STORY = (R / "stories/STORY-76-backup-readiness.md").read_text()
DEFECTS = json.loads((R / "policy/defects.json").read_text())
BLOCK = P.split("Story 76 (DEF-037): backup restore readiness")[1].split("Story 80 (DEF-041)")[0]
RENDER = BLOCK.split("function chilly_backup_readiness_render")[1]

class Story76(unittest.TestCase):
    def test_admin_only_status_page(self):
        self.assertIn("add_menu_page( 'Backup readiness', 'Backup readiness', 'manage_options', 'chilly-backup-readiness'", BLOCK)
        self.assertIn("add_action( 'admin_menu', 'chilly_backup_readiness_menu' )", BLOCK)
        # Render re-checks capability and host; menu alone is not the gate.
        self.assertIn("chilly_backup_readiness_decision( current_user_can( 'manage_options' ), chilly_catalogue_host_ok() )", RENDER)
        self.assertIn("return $can_manage && $host_ok ? 'show' : 'forbidden';", BLOCK)
        self.assertIn("array( 'response' => 403 )", RENDER)
        self.assertIn('data-backup-readiness="status"', RENDER)
        # No public surface: no shortcode, no nopriv handler, no AJAX/REST.
        for banned in ("add_shortcode", "admin_post", "wp_ajax",
                       "register_rest_route"):
            self.assertNotIn(banned, BLOCK, banned)
    def test_last_backup_unknown_honest(self):
        self.assertIn("'status' => 'unknown'", BLOCK)
        self.assertIn("No backup time is recorded by this site.", BLOCK)
        self.assertIn('data-last-backup="', RENDER)
        # Checklist items are unknown/manual only; nothing self-checks.
        self.assertIn("'state' => 'unknown'", BLOCK)
        self.assertIn("'state' => 'manual'", BLOCK)
        for banned in ("'state' => 'pass'", "'state' => 'done'",
                       "'state' => 'ready'", "checked"):
            self.assertNotIn(banned, BLOCK, banned)
    def test_manifest_counts_only(self):
        # Allowlisted keys, non-negative ints only, rest unknown/dropped.
        for key in ("catalogue_published", "catalogue_destinations",
                    "catalogue_categories", "users_total",
                    "dry_run_orders_total"):
            self.assertIn(key, BLOCK)
        self.assertIn("is_int( $value ) && $value >= 0 ? $value : null", BLOCK)
        # Counts reuse existing sources; storage error means unknown.
        self.assertIn("chilly_catalogue_live_counts_nullable()", BLOCK)
        # Per-query error capture: unreadable count is null, never 0.
        self.assertIn("$published_ok = '' === chilly_db_last_error()", P)
        self.assertIn("$categories_ok = '' === chilly_db_last_error()", P)
        self.assertIn("$destinations_ok = '' === chilly_db_last_error()", P)
        self.assertIn("$users_ok = '' === chilly_db_last_error()", BLOCK)
        self.assertIn("count_users()", BLOCK)
        self.assertIn("chilly_orders WHERE id > %d", BLOCK)
        self.assertIn("chilly_db_last_error()", BLOCK)
        self.assertIn('data-backup-manifest="counts"', RENDER)
        self.assertIn("null === $value ? 'unknown'", RENDER)
        # No personal data, no secret values, no download at all.
        for banned in ("user_email", "user_login", "post_content",
                       "option_value", "DB_PASSWORD", "Content-Disposition",
                       "readfile", "header("):
            self.assertNotIn(banned, BLOCK, banned)
    def test_drill_steps_no_restore(self):
        self.assertIn("function chilly_backup_restore_drill_steps", BLOCK)
        self.assertIn("separate staging clone", BLOCK)
        self.assertIn("Never restore over the live site as a drill.", BLOCK)
        self.assertIn("downloads nothing and restores nothing", BLOCK)
        # Nothing destructive, nothing written, no backup engine.
        for banned in ("DELETE FROM", "DROP TABLE", "TRUNCATE", "unlink",
                       "update_option", "wp_insert_post", "shell_exec",
                       "exec(", "fopen", "file_put_contents"):
            self.assertNotIn(banned, BLOCK, banned)
    def test_qa_locked_clause_and_defect(self):
        self.assertIn('rec("backup-readiness-locked"', QA)
        clause = QA.split("STORY 76")[1].split("STORY 80")[0]
        # Story 77 pattern: fetch with redirects off, never navigate.
        self.assertIn('adminLockedFetch("/wp-admin/admin.php?page=chilly-backup-readiness")', clause)
        self.assertIn("adminLocked(backupReadiness", clause)
        self.assertNotIn('go("/wp-admin', clause)
        self.assertIn("data-backup-readiness", clause)
        for banned in ("page.click", "page.fill", "request.post"):
            self.assertNotIn(banned, clause, banned)
        self.assertIn("DEF-037", STORY)
        self.assertIn("issue #115", STORY)
        self.assertIn("backup-readiness-locked", STORY)
        ids = [d["id"] for d in DEFECTS["defects"]]
        self.assertEqual(len(ids), len(set(ids)))
        self.assertEqual(ids, sorted(ids))  # append order, never exact tail
        i = ids.index("DEF-037")
        self.assertEqual(ids[i - 1], "DEF-036")  # anchored neighbour only
        entry = DEFECTS["defects"][i]
        self.assertEqual(entry["test"], "tests/test_story76_backup_readiness.py")
        self.assertIn("backup-readiness-locked", entry["marker"])
if __name__ == "__main__":
    unittest.main()
