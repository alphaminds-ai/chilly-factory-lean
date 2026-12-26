"""Story 163: MariaDB CAS proof in CI, lock files, parked PayRam."""
import os
import pathlib
import re
import shutil
import subprocess
import unittest

R = pathlib.Path(__file__).resolve().parents[1]
P = R / "wp-content/plugins/chilly-sweeproute"


def read(p):
    return p.read_text() if p.exists() else ""


CI = read(R / ".github/workflows/ci.yml")
STORY = read(R / "stories/STORY-163-mariadb-cas-lockfiles.md")
PLUGIN_PHP = "".join(
    read(p) for p in sorted(P.rglob("*.php"))
    if "tests" not in p.parts)
PARKED = read(R / "wp-content/plugins/chilly-payram/PARKED.md")


class TestStory163(unittest.TestCase):
    def test_story_contract_present(self):
        self.assertIn("Story 163", STORY)
        self.assertIn("## Ask Check Decide Save Pick", STORY)
        self.assertIn("CHILLY_SR_CAS_MYSQL_DSN", STORY)

    def test_mariadb_service_and_env_in_ci(self):
        self.assertIn("mariadb:", CI)
        self.assertRegex(CI, r"image:\s*mariadb:")
        for name in ("CHILLY_SR_CAS_MYSQL_DSN",
                     "CHILLY_SR_CAS_MYSQL_USER",
                     "CHILLY_SR_CAS_MYSQL_PASS"):
            self.assertIn(name, CI, name)
        self.assertIn("mysql:host=127.0.0.1", CI)

    def test_lockfiles_committed(self):
        self.assertTrue((R / "composer.lock").exists(),
                        "composer.lock missing")
        self.assertTrue((R / "package-lock.json").exists(),
                        "package-lock.json missing")
        self.assertIn('"playwright"', read(R / "package-lock.json"))

    def test_no_php_fee_arithmetic_operator_split_is_truth(self):
        # Operator split is truth; PHP only sums the three parts.
        self.assertIn("split_sum_matches", PLUGIN_PHP)
        self.assertIn("'platformFee'", PLUGIN_PHP)
        for banned in ("ceil(", "10000", "bps", "BPS"):
            self.assertNotIn(banned, PLUGIN_PHP, banned)

    def test_payram_parked_not_deleted(self):
        self.assertIn("parked", PARKED.lower())
        self.assertIn("not deleted", PARKED.lower())
        self.assertTrue(
            (R / "wp-content/plugins/chilly-payram"
             / "chilly-payram.php").exists())

    def test_cas_fixture_runs_exact_mysql_when_env_present(self):
        php = shutil.which("php")
        if php is None or not os.environ.get("CHILLY_SR_CAS_MYSQL_DSN"):
            # Local lane without php or MariaDB: static proof only.
            # CI provides both, and there this test must execute.
            self.assertNotIn("CI", os.environ)
            return
        proc = subprocess.run(
            [php, str(R / "tests/run-cas-db-fixtures.php")],
            capture_output=True, text=True)
        print(proc.stdout)
        self.assertEqual(proc.returncode, 0, proc.stdout + proc.stderr)
        self.assertIn("cas db engine mysql exact sql", proc.stdout)
        self.assertIn("CAS DB FIXTURES PASS", proc.stdout)


if __name__ == "__main__":
    unittest.main()
