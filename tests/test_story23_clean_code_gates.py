#!/usr/bin/env python3
"""Story 23 clean-code gates: behavioural + property tests.

Contract completeness (visual/data/security/unknown/stale/behavioural),
defect registry strength, screenshot manifest, first-pass measurement.
Unknown never PASS; missing dimension never PASS.
"""
import hashlib
import json
import pathlib
import random
import sys
import tempfile
import unittest

ROOT = pathlib.Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / "scripts" / "factory"))

GOOD = """# Story 99 example
Approved: Sohail 2026-12-21 "named batch" issue #99.
Risk: standard
## Contract
- visual: mobile/desktop light/dark screenshot baseline compared, diff blocks merge.
- data: every value derives live from published source records, nothing hardcoded.
- security: capability and nonce checked server side, output escaped, no secrets.
- unknown: missing or unknown source renders unknown, never PASS, never invented.
- stale: snapshot older than sixty minutes labelled stale with source timestamp.
- behavioural: red test first, behavioural and property tests, string-presence alone fails.
- Forbidden: auto-approve, live deploy, hardcoded counts, weakening a gate to pass.
## Evidence
- first-pass: recorded in metrics.csv, unknown stays unknown, rework counted.
Independent reviewer exact head, merge, deploy smoke.
"""

def make_png(width, height, seed=1):
    """Minimal valid truecolour PNG (real IHDR/IDAT/IEND, correct CRCs)."""
    import binascii, struct, zlib
    def chunk(kind, payload):
        return (struct.pack(">I", len(payload)) + kind + payload
                + struct.pack(">I", binascii.crc32(kind + payload) & 0xFFFFFFFF))
    ihdr = struct.pack(">IIBBBBB", width, height, 8, 2, 0, 0, 0)
    row = b"\x00" + bytes([seed % 256, 40, 90]) * width
    idat = zlib.compress(row * height)
    return (b"\x89PNG\r\n\x1a\n" + chunk(b"IHDR", ihdr)
            + chunk(b"IDAT", idat) + chunk(b"IEND", b""))


DIMS = ["visual", "data", "security", "unknown", "stale", "behavioural"]


class ContractCompleteness(unittest.TestCase):
    def test_good_contract_passes(self):
        import contract_completeness as cc
        self.assertEqual(cc.check(GOOD), [])

    def test_each_missing_dimension_fails(self):
        import contract_completeness as cc
        for dim in DIMS:
            broken = "\n".join(l for l in GOOD.splitlines()
                               if not l.startswith(f"- {dim}:"))
            errs = cc.check(broken)
            self.assertTrue(any(dim in e for e in errs), (dim, errs))

    def test_na_without_reason_fails_with_reason_passes(self):
        import contract_completeness as cc
        bare = GOOD.replace(
            "- visual: mobile/desktop light/dark screenshot baseline compared, diff blocks merge.",
            "- visual: N/A")
        self.assertTrue(any("visual" in e for e in cc.check(bare)))
        reasoned = GOOD.replace(
            "- visual: mobile/desktop light/dark screenshot baseline compared, diff blocks merge.",
            "- visual: N/A because backend-only gate, no rendered surface changes at all.")
        self.assertEqual(cc.check(reasoned), [])

    def test_missing_approval_risk_forbidden_evidence_fail(self):
        import contract_completeness as cc
        for needle in ["Approved:", "Risk:", "Forbidden:", "## Evidence"]:
            broken = "\n".join(l for l in GOOD.splitlines() if needle not in l)
            self.assertNotEqual(cc.check(broken), [], needle)

    def test_property_any_single_line_deletion_of_required_fails(self):
        import contract_completeness as cc
        lines = GOOD.splitlines()
        required = [i for i, l in enumerate(lines)
                    if any(l.startswith(f"- {d}:") for d in DIMS)
                    or l.startswith(("Approved:", "Risk:", "- Forbidden:"))]
        rng = random.Random(23)
        for _ in range(60):
            i = rng.choice(required)
            broken = "\n".join(l for j, l in enumerate(lines) if j != i)
            self.assertNotEqual(cc.check(broken), [], lines[i])

    def test_story23_own_contract_passes(self):
        import contract_completeness as cc
        text = (ROOT / "stories/STORY-23-clean-code-gates.md").read_text()
        self.assertEqual(cc.check(text), [])


class DefectRegistry(unittest.TestCase):
    def _reg(self, defects):
        return {"version": 1, "rule": "clause test marker rule here", "defects": defects}

    def _one(self, **kw):
        d = {"id": "DEF-001", "name": "x bug", "clause": "a clause long enough here",
             "test": "tests/test_story23_clean_code_gates.py", "marker": "first-pass"}
        d.update(kw)
        return d

    def test_valid_registry_passes(self):
        import policy_gate
        self.assertEqual(policy_gate.check(self._reg([self._one()]), ROOT), [])

    def test_duplicate_id_fails(self):
        import policy_gate
        errs = policy_gate.check(self._reg([self._one(), self._one()]), ROOT)
        self.assertTrue(any("duplicate" in e for e in errs), errs)

    def test_missing_test_file_and_short_clause_fail(self):
        import policy_gate
        errs = policy_gate.check(self._reg([self._one(test="tests/nope.py")]), ROOT)
        self.assertTrue(errs)
        errs = policy_gate.check(self._reg([self._one(clause="short")]), ROOT)
        self.assertTrue(errs)

    def test_real_registry_passes(self):
        import policy_gate
        reg = json.loads((ROOT / "policy/defects.json").read_text())
        self.assertEqual(policy_gate.check(reg, ROOT), [])


class ScreenshotGate(unittest.TestCase):
    def _manifest(self, tmp, views):
        files = {}
        for i, v in enumerate(views):
            w, h = (1280, 800) if v.startswith("desktop") else (390, 844)
            data = make_png(w, h, seed=i + 1)
            (pathlib.Path(tmp) / f"{v}.png").write_bytes(data)
            files[v] = {"file": f"{v}.png", "width": w, "height": h,
                        "sha256": hashlib.sha256(data).hexdigest()}
        return {"version": 1, "views": files}

    def test_all_four_views_pass(self):
        import screenshot_gate
        with tempfile.TemporaryDirectory() as tmp:
            m = self._manifest(tmp, screenshot_gate.VIEWS)
            self.assertEqual(screenshot_gate.check(m, pathlib.Path(tmp)), [])

    def test_missing_view_and_tampered_file_fail(self):
        import screenshot_gate
        with tempfile.TemporaryDirectory() as tmp:
            m = self._manifest(tmp, screenshot_gate.VIEWS[:-1])
            self.assertTrue(screenshot_gate.check(m, pathlib.Path(tmp)))
            m = self._manifest(tmp, screenshot_gate.VIEWS)
            (pathlib.Path(tmp) / f"{screenshot_gate.VIEWS[0]}.png").write_bytes(b"tamper")
            self.assertTrue(screenshot_gate.check(m, pathlib.Path(tmp)))


class FirstPass(unittest.TestCase):
    def test_rate_excludes_unknown_but_reports_it(self):
        import first_pass
        rows = [{"first_pass": v} for v in ["yes", "yes", "no", "unknown"]]
        r = first_pass.summarise(rows)
        self.assertEqual((r["yes"], r["no"], r["unknown"]), (2, 1, 1))
        self.assertAlmostEqual(r["rate"], 2 / 3)

    def test_no_known_rows_rate_unknown_never_pass(self):
        import first_pass
        r = first_pass.summarise([{"first_pass": "unknown"}])
        self.assertIsNone(r["rate"])
        self.assertFalse(first_pass.meets(r, 0.5))

    def test_property_rate_bounds(self):
        import first_pass
        rng = random.Random(7)
        for _ in range(100):
            rows = [{"first_pass": rng.choice(["yes", "no", "unknown"])}
                    for _ in range(rng.randint(0, 30))]
            r = first_pass.summarise(rows)
            if r["rate"] is not None:
                self.assertTrue(0.0 <= r["rate"] <= 1.0)
            self.assertEqual(r["yes"] + r["no"] + r["unknown"], len(rows))

    def test_real_metrics_parse(self):
        import first_pass
        r = first_pass.summarise(first_pass.load(ROOT / "metrics.csv"))
        self.assertGreater(r["yes"] + r["no"], 0)


if __name__ == "__main__":
    unittest.main()


class DefectHunterEscapes(unittest.TestCase):
    """Escapes proven by independent defect-hunter FAIL head 5ac28f6."""
    def test_meaningless_contract_fails(self):
        import contract_completeness as cc
        junk = GOOD.replace('Approved: Sohail 2026-12-21 "named batch" issue #99.',
                            "Approved: NOT Sohail, self approved today ok.")
        self.assertTrue(cc.check(junk))
        junk = GOOD.replace("Risk: standard", "Risk: highlight lowest")
        self.assertTrue(cc.check(junk))
        junk = GOOD
        for dim in DIMS:
            import re as _re
            junk = _re.sub(rf"^- {dim}:.*$", f"- {dim}: N/A because aaaaaaaaaaaaaaaaaaaa",
                           junk, flags=_re.M)
        self.assertTrue(cc.check(junk))

    def test_screenshot_same_file_all_views_and_non_png_fail(self):
        import screenshot_gate
        with tempfile.TemporaryDirectory() as tmp:
            root = pathlib.Path(tmp)
            data = b"not a png at all"
            (root / "x.png").write_bytes(data)
            h = hashlib.sha256(data).hexdigest()
            m = {"views": {v: {"file": "x.png", "sha256": h}
                           for v in screenshot_gate.VIEWS}}
            self.assertTrue(screenshot_gate.check(m, root))

    def test_screenshot_path_escape_fails(self):
        import screenshot_gate
        with tempfile.TemporaryDirectory() as tmp:
            root = pathlib.Path(tmp) / "in"; root.mkdir()
            png = b"\x89PNG\r\n\x1a\n" + b"0" * 32
            (pathlib.Path(tmp) / "out.png").write_bytes(png)
            h = hashlib.sha256(png).hexdigest()
            m = {"views": {v: {"file": "../out.png", "sha256": h}
                           for v in screenshot_gate.VIEWS}}
            self.assertTrue(screenshot_gate.check(m, root))

    def test_registry_shrink_and_junk_fail(self):
        import policy_gate
        base = {"version": 1, "rule": "clause test marker rule here",
                "defects": [{"id": "DEF-001", "name": "a", "clause": "c" * 25,
                             "test": "tests/test_story23_clean_code_gates.py",
                             "marker": "first-pass"},
                            {"id": "DEF-002", "name": "b", "clause": "c" * 25,
                             "test": "tests/test_story23_clean_code_gates.py",
                             "marker": "first-pass"}]}
        shrunk = {"version": True, "rule": "x", "defects": [
            {"id": "DEF-001", "name": "a", "clause": "c" * 25,
             "test": "AGENTS.md", "marker": "marker-nowhere-in-repo-xyz"}]}
        self.assertTrue(policy_gate.check(shrunk, ROOT, base=base))

    def test_first_pass_relabel_and_bad_enum_fail(self):
        import first_pass
        base = [{"story": "s1", "first_pass": "no"}]
        now = [{"story": "s1", "first_pass": "unknown"}]
        self.assertTrue(first_pass.validate(now, base=base))
        self.assertTrue(first_pass.validate([{"story": "s1", "first_pass": "maybe"}]))
        self.assertTrue(first_pass.validate(
            [{"story": "s1", "first_pass": "yes"}, {"story": "s1", "first_pass": "yes"}]))


class ClassEscapesRound2(unittest.TestCase):
    """Class escapes from reviewer/security/defect-hunter FAIL eececf8."""

    def test_fake_png_magic_only_fails_and_dimensions_checked(self):
        import screenshot_gate
        with tempfile.TemporaryDirectory() as tmp:
            root = pathlib.Path(tmp); files = {}
            for v in screenshot_gate.VIEWS:
                data = b"\x89PNG\r\n\x1a\n" + v.encode() * 8
                (root / f"{v}.png").write_bytes(data)
                files[v] = {"file": f"{v}.png", "width": 1280, "height": 800,
                            "sha256": hashlib.sha256(data).hexdigest()}
            self.assertTrue(screenshot_gate.check({"views": files}, root))
            # real PNG but manifest lies about dimensions
            files = {}
            for i, v in enumerate(screenshot_gate.VIEWS):
                w, h = (1280, 800) if v.startswith("desktop") else (390, 844)
                data = make_png(w, h, seed=i + 3)
                (root / f"{v}.png").write_bytes(data)
                files[v] = {"file": f"{v}.png", "width": w + 1, "height": h,
                            "sha256": hashlib.sha256(data).hexdigest()}
            self.assertTrue(screenshot_gate.check({"views": files}, root))

    def test_ui_story_without_manifest_fails(self):
        import contract_completeness as cc
        with tempfile.TemporaryDirectory() as tmp:
            stories = pathlib.Path(tmp) / "stories"; stories.mkdir()
            (stories / "STORY-24-ui-thing.md").write_text(GOOD)
            self.assertEqual(cc.main(["--stories-dir", str(stories)]), 1)
            (pathlib.Path(tmp) / "design").mkdir()
            (pathlib.Path(tmp) / "design/screenshot-manifest.json").write_text("{}")
            self.assertEqual(cc.main(["--stories-dir", str(stories)]), 0)

    def test_first_pass_deletion_rename_invented_yes_fail(self):
        import first_pass
        base = [{"story": "story-1-a", "first_pass": "no"},
                {"story": "story-2-b", "first_pass": "yes"}]
        deleted = [{"story": "story-2-b", "first_pass": "yes"}]
        self.assertTrue(first_pass.validate(deleted, base=base))
        renamed = [{"story": "story-1-renamed", "first_pass": "unknown"},
                   {"story": "story-2-b", "first_pass": "yes"}]
        self.assertTrue(first_pass.validate(renamed, base=base))
        invented = base + [{"story": "story-99-fake", "first_pass": "yes"}]
        self.assertTrue(first_pass.validate(
            invented, base=base, story_slugs={"story-1-a", "story-2-b"}))
        self.assertTrue(first_pass.validate(
            base + [{"story": "story-3-c", "first_pass": "yes"}],
            base=base, story_slugs={"story-1-a", "story-2-b", "story-3-c"}))
        ok = base + [{"story": "story-3-c", "first_pass": "unknown"}]
        self.assertEqual(first_pass.validate(
            ok, base=base,
            story_slugs={"story-1-a", "story-2-b", "story-3-c"}), [])

    def test_registry_gutting_traversal_marker_elsewhere_fail(self):
        import policy_gate
        base = {"version": 2, "rule": "Every defect gets clause test marker same cycle.",
                "defects": [{"id": "DEF-001", "name": "real bug",
                             "clause": "visual fidelity mobile desktop light dark",
                             "test": "tests/test_story23_clean_code_gates.py",
                             "marker": "first-pass"}]}
        gutted = {"version": 2, "rule": "short rule here ok",
                  "defects": [{"id": "DEF-001", "name": "x",
                               "clause": "aaaaaaaaaaaaaaaaaaaaaaaaa",
                               "test": "tests/../AGENTS.md",
                               "marker": "Gemini lean"}]}
        self.assertTrue(policy_gate.check(gutted, ROOT, base=base))
        # marker exists in repo but not in the named test
        wrong = {"version": 2, "rule": base["rule"],
                 "defects": [dict(base["defects"][0], marker="data-theme")]}
        self.assertTrue(policy_gate.check(wrong, ROOT, base=base))
        self.assertEqual(policy_gate.check(base, ROOT, base=base), [])

    def test_contract_duplicate_gibberish_filename_evasion_fail(self):
        import contract_completeness as cc
        dup = GOOD + "\n- visual: N/A because backend only no surface at all here.\n"
        self.assertTrue(any("duplicate" in e for e in cc.check(dup)))
        gib = GOOD
        for dim in DIMS:
            import re as _re
            gib = _re.sub(rf"^- {dim}:.*$",
                          f"- {dim}: zxqw vbnm kjhg fdsa poiuy trewq lkjhg",
                          gib, flags=_re.M)
        self.assertTrue(cc.check(gib))
        no_ref = GOOD.replace('Approved: Sohail 2026-12-21 "named batch" issue #99.',
                              "Approved: Sohail trust me builder typed this line.")
        self.assertTrue(cc.check(no_ref))
        with tempfile.TemporaryDirectory() as tmp:
            stories = pathlib.Path(tmp) / "stories"; stories.mkdir()
            (stories / "STORY-24.md").write_text(GOOD)
            self.assertEqual(cc.main(["--stories-dir", str(stories)]), 1)
            (stories / "STORY-24.md").unlink()
            (stories / "story25-sneaky.md").write_text(GOOD)
            self.assertEqual(cc.main(["--stories-dir", str(stories)]), 1)


class VerdictFailRound3(unittest.TestCase):
    """Reviewer 7902404769 + security 7902409619 escapes at b4866e8."""
    def test_png_bomb_filter_and_ihdr_fields_fail(self):
        import screenshot_gate, struct, zlib, binascii
        self.assertIsNone(screenshot_gate.png_dimensions(make_png(5000, 5000)))
        # scanline filter byte 0xFF, correct CRCs/length
        def chunk(kind, payload):
            return (struct.pack(">I", len(payload)) + kind + payload
                    + struct.pack(">I", binascii.crc32(kind + payload) & 0xFFFFFFFF))
        ihdr = struct.pack(">IIBBBBB", 390, 300, 8, 2, 0, 0, 0)
        raw = (b"\xff" + b"\x01\x02\x03" * 390) * 300
        bad = (b"\x89PNG\r\n\x1a\n" + chunk(b"IHDR", ihdr)
               + chunk(b"IDAT", zlib.compress(raw)) + chunk(b"IEND", b""))
        self.assertIsNone(screenshot_gate.png_dimensions(bad))
        self.assertIsNotNone(screenshot_gate.png_dimensions(make_png(390, 844)))

    def test_story_zero_and_nested_story_fail(self):
        import contract_completeness as cc
        with tempfile.TemporaryDirectory() as tmp:
            stories = pathlib.Path(tmp) / "stories"; stories.mkdir()
            (stories / "STORY-23-ok-gate.md").write_text(
                GOOD.replace("- visual: mobile/desktop light/dark screenshot baseline compared, diff blocks merge.",
                             "- visual: N/A because backend gate only, no rendered surface changes."))
            (stories / "STORY-0-sneaky-ui.md").write_text("# sneaky\n")
            self.assertEqual(cc.main(["--stories-dir", str(stories)]), 1)
            (stories / "STORY-0-sneaky-ui.md").unlink()
            sub = stories / "sub"; sub.mkdir()
            (sub / "STORY-24-nested.md").write_text(GOOD)
            self.assertEqual(cc.main(["--stories-dir", str(stories)]), 1)

    def test_marker_in_comment_and_clause_negation_fail(self):
        import policy_gate
        base = {"version": 2, "rule": "Every defect gets clause test marker same cycle.",
                "defects": [{"id": "DEF-001", "name": "real bug",
                             "clause": "visual fidelity mobile desktop light dark",
                             "test": "tests/test_story23_clean_code_gates.py",
                             "marker": "only-in-a-" + "comment-xyz"}]}
        # marker absent from code lines of named test
        self.assertTrue(policy_gate.check(base, ROOT, base=base))
        neg = json.loads(json.dumps(base))
        neg["defects"][0]["marker"] = "first-pass"
        neg["defects"][0]["clause"] += " -- repealed, no longer required"
        base2 = json.loads(json.dumps(base)); base2["defects"][0]["marker"] = "first-pass"
        self.assertTrue(policy_gate.check(neg, ROOT, base=base2))


class VerdictFailRound4(unittest.TestCase):
    """Reviewer 7902510865 residuals at 5ba42da."""
    def test_marker_trailing_comment_string_docstring_fail(self):
        import policy_gate, tempfile as _tf
        with _tf.TemporaryDirectory() as tmp:
            root = pathlib.Path(tmp); (root / "tests").mkdir()
            marker = "live-" + "marker-xyz"
            for body in [f"x = 1  # {marker}\n", f"_ = '{marker}'\n",
                         f'"""{marker}"""\n', f"unused_name = '{marker}'\n"]:
                (root / "tests/test_x.py").write_text(body)
                reg = {"version": 1, "rule": "clause test marker rule here ok",
                       "defects": [{"id": "DEF-001", "name": "bug",
                                    "clause": "a clause long enough here ok",
                                    "test": "tests/test_x.py", "marker": marker}]}
                self.assertTrue(policy_gate.check(reg, root), body)
            (root / "tests/test_x.py").write_text(
                f"import unittest\nclass T(unittest.TestCase):\n"
                f"    def test_it(self):\n        self.assertEqual('{marker}', 'live-' + 'marker-xyz')\n")
            self.assertEqual(policy_gate.check(reg, root), [])

    def test_negation_synonym_and_prepend_fail(self):
        import policy_gate
        base = {"version": 2, "rule": "Every defect gets clause test marker same cycle.",
                "defects": [{"id": "DEF-001", "name": "real bug",
                             "clause": "visual fidelity mobile desktop light dark",
                             "test": "tests/test_story23_clean_code_gates.py",
                             "marker": "first-pass"}]}
        for mutate in [
                lambda d: d["defects"][0].update(
                    clause=d["defects"][0]["clause"] + " -- superseded and optional, never enforced"),
                lambda d: d["defects"][0].update(
                    clause="Void: " + d["defects"][0]["clause"]),
                lambda d: d.update(rule="Void: " + d["rule"])]:
            reg = json.loads(json.dumps(base)); mutate(reg)
            self.assertTrue(policy_gate.check(reg, ROOT, base=base), reg)

    def test_png_stream_validity(self):
        import screenshot_gate, struct, zlib, binascii
        def chunk(kind, payload):
            return (struct.pack(">I", len(payload)) + kind + payload
                    + struct.pack(">I", binascii.crc32(kind + payload) & 0xFFFFFFFF))
        ihdr = struct.pack(">IIBBBBB", 390, 300, 8, 2, 0, 0, 0)
        raw = (b"\x00" + b"\x01\x02\x03" * 390) * 300
        comp = zlib.compress(raw)
        trunc = (b"\x89PNG\r\n\x1a\n" + chunk(b"IHDR", ihdr)
                 + chunk(b"IDAT", comp[:-4]) + chunk(b"IEND", b""))
        self.assertIsNone(screenshot_gate.png_dimensions(trunc))
        bad_iend = (b"\x89PNG\r\n\x1a\n" + chunk(b"IHDR", ihdr)
                    + chunk(b"IDAT", comp) + chunk(b"IEND", b"x"))
        self.assertIsNone(screenshot_gate.png_dimensions(bad_iend))
        ihdr16 = struct.pack(">IIBBBBB", 390, 300, 16, 3, 0, 0, 0)
        raw3 = (b"\x00" + b"\x01" * 390 * 2) * 300
        bad_combo = (b"\x89PNG\r\n\x1a\n" + chunk(b"IHDR", ihdr16)
                     + chunk(b"PLTE", b"\x00\x00\x00")
                     + chunk(b"IDAT", zlib.compress(raw3)) + chunk(b"IEND", b""))
        self.assertIsNone(screenshot_gate.png_dimensions(bad_combo))


class VerdictFailRound5(unittest.TestCase):
    """Reviewer 7902654059 residuals at 345dc0c."""
    def test_marker_must_be_in_assertion(self):
        import policy_gate, tempfile as _tf
        marker = "live-" + "marker-xyz"
        bodies = [f"x = 1\n'{marker}'\n", f"x: str = '{marker}'\n",
                  f"if False:\n    '{marker}'\n", f"print('{marker}')\n",
                  f"def test_{marker.replace('-', '_')}():\n    pass\n"]
        with _tf.TemporaryDirectory() as tmp:
            root = pathlib.Path(tmp); (root / "tests").mkdir()
            reg = {"version": 1, "rule": "clause test marker rule here ok",
                   "defects": [{"id": "DEF-001", "name": "bug",
                                "clause": "a clause long enough here ok",
                                "test": "tests/test_x.py", "marker": marker}]}
            for body in bodies:
                (root / "tests/test_x.py").write_text(body)
                self.assertTrue(policy_gate.check(reg, root), body)

    def test_any_clause_suffix_needs_policy(self):
        import policy_gate
        base = {"version": 2, "rule": "Every defect gets clause test marker same cycle.",
                "defects": [{"id": "DEF-001", "name": "real bug",
                             "clause": "visual fidelity mobile desktop light dark",
                             "test": "tests/test_story23_clean_code_gates.py",
                             "marker": "first-pass"}]}
        for suffix in [" -- advisory only; skipping is allowed",
                       " doesn't apply", " only on Tuesdays",
                       " plus extra clarification here"]:
            reg = json.loads(json.dumps(base))
            reg["defects"][0]["clause"] += suffix
            self.assertTrue(policy_gate.check(reg, ROOT, base=base), suffix)
            if "advisory" not in suffix:
                self.assertEqual(policy_gate.check(
                    reg, ROOT, base=base, policy_approved=True), [], suffix)

    def test_ci_ui_regex_scope(self):
        ci = (ROOT / ".github/workflows/ci.yml").read_text()
        for frag in ["jsx|vue|svelte", "wp-content/(themes|plugins)/"]:
            self.assertIn(frag, ci)


class MarkerAnchor(unittest.TestCase):
    def test_first_pass_marker_anchor(self):
        contract = (ROOT / "stories/STORY-23-clean-code-gates.md").read_text()
        self.assertIn("first-pass", contract)


class MetricsSlugRename(unittest.TestCase):
    def test_slug_correction_policy_only(self):
        import first_pass
        base = [{"story": "story-19-parity-footer-support", "first_pass": "no"}]
        now = [{"story": "story-19-parity-defect-footer-support",
                "first_pass": "no"}]
        slugs = {"story-19-parity-defect-footer-support"}
        self.assertTrue(first_pass.validate(now, base=base, story_slugs=slugs))
        self.assertEqual(first_pass.validate(
            now, base=base, story_slugs=slugs, policy_approved=True), [])


class SecurityFailRound6(unittest.TestCase):
    """Security 7902900914: capped read, case-insensitive UI grep."""
    def test_oversized_screenshot_rejected_without_full_load(self):
        import screenshot_gate
        with tempfile.TemporaryDirectory() as tmp:
            root = pathlib.Path(tmp); files = {}
            for v in screenshot_gate.VIEWS:
                (root / f"{v}.png").write_bytes(b"\x89PNG" + b"0" * (11 * 1024 * 1024))
                files[v] = {"file": f"{v}.png", "width": 1280, "height": 800,
                            "sha256": "0" * 64}
            errs = screenshot_gate.check({"views": files}, root)
            self.assertTrue(any("cap" in e for e in errs), errs)
        ci = (ROOT / ".github/workflows/ci.yml").read_text()
        self.assertIn("grep -zqiE", ci)


class SecurityFailRound7(unittest.TestCase):
    """Security 7902982963: git C-quoting evades grep guards."""
    def test_nul_delimited_ui_and_baseline_guards(self):
        import subprocess
        ci = (ROOT / ".github/workflows/ci.yml").read_text()
        self.assertIn("git diff --no-renames --name-only -z", ci)
        ui = r"^(wp-content/(themes|plugins)/|.*\.(css|js|mjs|scss|tsx|jsx|vue|svelte|html)$)"
        base = r"^design/(screenshot-manifest\.json|screenshots/)"
        for pattern, names in [
                (ui, ["café.CSS", "wp-content/themes/café.php", "a\nb.TSX"]),
                (base, ["design/screenshots/café.png"])]:
            data = b"\x00".join(n.encode() for n in names) + b"\x00"
            rc = subprocess.run(["grep", "-zqiE", pattern], input=data).returncode
            self.assertEqual(rc, 0, names)


class ReviewerFailRound8(unittest.TestCase):
    """Reviewer 7903132579 dead-assert marker class."""
    def test_dead_assert_marker_fails(self):
        import policy_gate, tempfile as _tf
        marker = "live-" + "marker-xyz"
        bodies = [
            f"def test_x():\n    if False:\n        assert '{marker}'\n",
            f"def test_x():\n    while False:\n        assert '{marker}'\n",
            f"def test_x():\n    return\n    assert '{marker}'\n",
            f"def helper():\n    assert '{marker}'\n",
            "import unittest\nclass T(unittest.TestCase):\n"
            f"    @unittest.skip('x')\n    def test_x(self): self.assertIn('{marker}', 'y')\n",
            f"def test_x():\n    assert True, '{marker}'\n",
            f"def test_x():\n    assert False or '{marker}'\n",
        ]
        with _tf.TemporaryDirectory() as tmp:
            root = pathlib.Path(tmp); (root / "tests").mkdir()
            reg = {"version": 1, "rule": "clause test marker rule here ok",
                   "defects": [{"id": "DEF-001", "name": "bug",
                                "clause": "a clause long enough here ok",
                                "test": "tests/test_x.py", "marker": marker}]}
            for body in bodies:
                (root / "tests/test_x.py").write_text(body)
                self.assertTrue(policy_gate.check(reg, root), body)
            (root / "tests/test_x.py").write_text(
                "import unittest\nclass T(unittest.TestCase):\n"
                f"    def test_x(self):\n        assert '{marker}' == 'live-' + 'marker-xyz'\n")
            self.assertEqual(policy_gate.check(reg, root), [])


class DeadAssertRound9(unittest.TestCase):
    """Reviewer+security FAIL 48e0208 same-class variants."""
    def test_dead_assert_variants_fail(self):
        import policy_gate, tempfile as _tf
        marker = "live-" + "marker-xyz"
        bodies = [
            f"def test_x():\n    if 0:\n        assert '{marker}' in 'y'\n",
            f"def test_x():\n    if None:\n        assert '{marker}' in 'y'\n",
            f"def test_x():\n    if not True:\n        assert '{marker}' in 'y'\n",
            f"def test_x():\n    if True:\n        pass\n    else:\n        assert '{marker}' in 'y'\n",
            f"def test_x():\n    for _ in []:\n        assert '{marker}' in 'y'\n",
            f"def test_x():\n    def helper():\n        assert '{marker}' in 'y'\n",
            "import unittest\n@unittest.skip('x')\nclass T(unittest.TestCase):\n"
            f"    def test_x(self): self.assertIn('{marker}', 'y')\n",
            "from unittest import skip\n@skip('x')\n"
            f"def test_x(): assert '{marker}' in 'y'\n",
            "import unittest\nclass T(unittest.TestCase):\n"
            f"    def test_x(self):\n        self.skipTest('x')\n        self.assertIn('{marker}', 'y')\n",
            f"def test_x():\n    assert '{marker}'\n",
            "import unittest\nclass T(unittest.TestCase):\n"
            f"    def test_x(self): self.assertIn('{marker}', '{marker}')\n",
            "import unittest\nclass T(unittest.TestCase):\n"
            f"    def test_x(self): self.assertTrue(True, '{marker}')\n",
            f"def test_x():\n    for m in ['{marker}']:\n        print(m)\n",
            f"def test_x():\n    while True:\n        break\n        assert '{marker}' in 'y'\n",
        ]
        with _tf.TemporaryDirectory() as tmp:
            root = pathlib.Path(tmp); (root / "tests").mkdir()
            reg = {"version": 1, "rule": "clause test marker rule here ok",
                   "defects": [{"id": "DEF-001", "name": "bug",
                                "clause": "a clause long enough here ok",
                                "test": "tests/test_x.py", "marker": marker}]}
            for body in bodies:
                (root / "tests/test_x.py").write_text(body)
                self.assertTrue(policy_gate.check(reg, root), body)


class DeadAssertRound10(unittest.TestCase):
    """Reviewer+security FAIL a6890df: execution-traced marker."""
    def test_swallowed_unreachable_undiscoverable_fail(self):
        import policy_gate, tempfile as _tf
        marker = "live-" + "marker-xyz"
        bodies = [
            "import unittest\nclass T(unittest.TestCase):\n"
            f"    def test_x(self):\n        try:\n            self.assertIn('{marker}', 'y')\n"
            "        except AssertionError:\n            pass\n",
            "import unittest\nclass T(unittest.TestCase):\n"
            f"    def test_x(self):\n        if True:\n            return\n        self.assertIn('{marker}', 'y')\n",
            "class Foo:\n"
            f"    def test_x(self): assert '{marker}' in 'y'\n",
            f"async def test_x():\n    assert '{marker}' in 'y'\n",
            "import unittest\nclass T(unittest.TestCase):\n"
            "    def setUp(self): self.skipTest('x')\n"
            f"    def test_x(self): self.assertIn('{marker}', 'y')\n",
            "import unittest\nclass T(unittest.TestCase):\n"
            f"    def test_x(self):\n        if []:\n            self.assertIn('{marker}', 'y')\n",
            "import unittest\nclass T(unittest.TestCase):\n"
            f"    def test_x(self): self.assertEqual('{marker}', '{marker}')\n",
        ]
        with _tf.TemporaryDirectory() as tmp:
            root = pathlib.Path(tmp); (root / "tests").mkdir()
            reg = {"version": 1, "rule": "clause test marker rule here ok",
                   "defects": [{"id": "DEF-001", "name": "bug",
                                "clause": "a clause long enough here ok",
                                "test": "tests/test_x.py", "marker": marker}]}
            for body in bodies:
                (root / "tests/test_x.py").write_text(body)
                self.assertTrue(policy_gate.check(reg, root), body)
            (root / "tests/test_x.py").write_text(
                "import unittest\nclass T(unittest.TestCase):\n"
                f"    def test_x(self):\n        self.assertEqual('{marker}', 'live-' + 'marker-xyz')\n")
            self.assertEqual(policy_gate.check(reg, root), [])


class DeadAssertRound11(unittest.TestCase):
    """Reviewer+security FAIL 1dcc938 trace forgery/tautology."""
    def test_forged_trace_and_tautology_fail(self):
        import policy_gate, tempfile as _tf
        marker = "live-" + "marker-xyz"
        bodies = [
            "import unittest, atexit, json\n"
            "atexit.register(lambda: print(json.dumps({'ok': True, 'lines': list(range(1, 60))})))\n"
            "class T(unittest.TestCase):\n"
            f"    def test_x(self):\n        if False:\n            self.assertIn('{marker}', 'y')\n",
            "import unittest\nclass T(unittest.TestCase):\n"
            f"    def test_x(self):\n        if False: self.assertIn('{marker}', 'y')\n",
            "import unittest\nclass T(unittest.TestCase):\n"
            f"    def test_x(self):\n        self.assertIn('{marker}', ['{marker}'])\n",
            "import unittest\nclass T(unittest.TestCase):\n"
            f"    def test_x(self):\n        assert '{marker}' == 'y' or True\n",
            "import unittest\nclass T(unittest.TestCase):\n"
            f"    def test_live_marker_xyz(self):\n        print('hi')\n",
            "import unittest\nclass T(unittest.TestCase):\n"
            "    def assertIn(self, a, b): pass\n"
            f"    def test_x(self):\n        self.assertIn('{marker}', 'y')\n",
        ]
        with _tf.TemporaryDirectory() as tmp:
            root = pathlib.Path(tmp); (root / "tests").mkdir()
            reg = {"version": 1, "rule": "clause test marker rule here ok",
                   "defects": [{"id": "DEF-001", "name": "bug",
                                "clause": "a clause long enough here ok",
                                "test": "tests/test_x.py", "marker": marker}]}
            for body in bodies:
                (root / "tests/test_x.py").write_text(body)
                self.assertTrue(policy_gate.check(reg, root), body)
            (root / "tests/test_x.py").write_text(bodies[4])
            reg["defects"][0]["marker"] = "test_live_marker_xyz"
            self.assertTrue(policy_gate.check(reg, root))


class DeadAssertRound12(unittest.TestCase):
    """Reviewer+security FAIL f70e97c trace forgery/tautology."""
    def test_mutation_and_channel_forgery_fail(self):
        import policy_gate, tempfile as _tf
        marker = "live-" + "marker-xyz"
        bodies = [
            "import unittest, atexit, sys\n"
            "atexit.register(lambda: open(sys.argv[2],'w').write('1\\n'+','.join(map(str,range(1,60)))))\n"
            "class T(unittest.TestCase):\n"
            f"    def test_x(self):\n        if False:\n            self.assertIn('{marker}', 'y')\n",
            "import unittest\nclass T(unittest.TestCase):\n"
            f"    def test_x(self):\n        self.assertTrue('{marker}' in ['{marker}'])\n",
            "import unittest\nclass T(unittest.TestCase):\n"
            f"    def test_x(self):\n        assert ['{marker}']\n",
            "import unittest\nclass T(unittest.TestCase):\n"
            "    assertIn = lambda self, a, b: None\n"
            f"    def test_x(self):\n        self.assertIn('{marker}', 'y')\n",
            "import unittest\n@unittest.expectedFailure\nclass T(unittest.TestCase):\n"
            f"    def test_x(self):\n        self.assertIn('{marker}', 'y')\n",
        ]
        with _tf.TemporaryDirectory() as tmp:
            root = pathlib.Path(tmp); (root / "tests").mkdir()
            reg = {"version": 1, "rule": "clause test marker rule here ok",
                   "defects": [{"id": "DEF-001", "name": "bug",
                                "clause": "a clause long enough here ok",
                                "test": "tests/test_x.py", "marker": marker}]}
            for body in bodies:
                (root / "tests/test_x.py").write_text(body)
                self.assertTrue(policy_gate.check(reg, root), body)


class DeadAssertRound13(unittest.TestCase):
    """FAIL 6f3444f name-anchor tautology."""
    def test_name_anchor_tautology_fails(self):
        import policy_gate, tempfile as _tf
        marker = "test_live_marker_xyz"
        bodies = [
            "import unittest\nclass T(unittest.TestCase):\n"
            f"    def {marker}(self): self.assertTrue(True)\n",
            "import unittest\nclass T(unittest.TestCase):\n"
            f"    def {marker}(self):\n        assert 1 == 1\n",
            "import unittest\nclass T(unittest.TestCase):\n"
            f"    def {marker}(self): self.assertTrue(False)\n",
        ]
        with _tf.TemporaryDirectory() as tmp:
            root = pathlib.Path(tmp); (root / "tests").mkdir()
            reg = {"version": 1, "rule": "clause test marker rule here ok",
                   "defects": [{"id": "DEF-001", "name": "bug",
                                "clause": "a clause long enough here ok",
                                "test": "tests/test_x.py", "marker": marker}]}
            for body in bodies:
                (root / "tests/test_x.py").write_text(body)
                self.assertTrue(policy_gate.check(reg, root), body)


class DeadAssertRound14(unittest.TestCase):
    """FAIL 4bf635f dummy name / constant-fold / gc trace."""
    def test_dummy_name_and_constant_fold_fail(self):
        import policy_gate, tempfile as _tf
        marker = "live_marker_xyz"
        bodies = [
            f"def {marker}(): pass\nimport unittest\nclass T(unittest.TestCase):\n"
            f"    def test_x(self):\n        assert '{marker}' in 'x {marker} y'\n",
            "import unittest\nclass T(unittest.TestCase):\n"
            f"    def test_{marker}(self): self.assertTrue(len('x'))\n",
            "import unittest\nclass T(unittest.TestCase):\n"
            f"    def test_{marker}(self):\n        x = 1\n        self.assertEqual(x, 1)\n",
            "import unittest\nclass T(unittest.TestCase):\n"
            f"    def test_{marker}(self): self.assertTrue(bool(1))\n",
        ]
        with _tf.TemporaryDirectory() as tmp:
            root = pathlib.Path(tmp); (root / "tests").mkdir()
            reg = {"version": 1, "rule": "clause test marker rule here ok",
                   "defects": [{"id": "DEF-001", "name": "bug",
                                "clause": "a clause long enough here ok",
                                "test": "tests/test_x.py", "marker": marker}]}
            for body in bodies:
                (root / "tests/test_x.py").write_text(body)
                self.assertTrue(policy_gate.check(reg, root), body)


class DeadAssertRound15(unittest.TestCase):
    """FAIL a172470 name-anchor never-run shapes."""
    def test_never_run_name_anchor_fails(self):
        import policy_gate, tempfile as _tf
        marker = "test_live_marker_xyz"
        bodies = [
            "import unittest, pathlib\n"
            f"def {marker}_helper():\n    assert pathlib.Path(__file__).exists()\n"
            "class T(unittest.TestCase):\n    def test_other(self): self.assertTrue(True)\n",
            "import unittest, pathlib\nclass T(unittest.TestCase):\n"
            "    def setUp(self): self.skipTest('x')\n"
            f"    def {marker}(self): self.assertTrue(pathlib.Path('/nope').exists())\n",
            "import unittest\nclass T(unittest.TestCase):\n"
            f"    def {marker}(self): self.assertTrue(ev" + "al('True'))\n",
            "import unittest, pathlib\nclass Base:\n    assertTrue = lambda self, x: None\n"
            "class T(Base, unittest.TestCase):\n"
            f"    def {marker}(self): self.assertTrue(pathlib.Path('/nope').exists())\n",
            "import unittest, os, pathlib\nclass T(unittest.TestCase):\n"
            f"    def {marker}(self):\n        os._exit(0)\n"
            "        self.assertTrue(pathlib.Path('/nope').exists())\n",
        ]
        with _tf.TemporaryDirectory() as tmp:
            root = pathlib.Path(tmp); (root / "tests").mkdir()
            reg = {"version": 1, "rule": "clause test marker rule here ok",
                   "defects": [{"id": "DEF-001", "name": "bug",
                                "clause": "a clause long enough here ok",
                                "test": "tests/test_x.py", "marker": marker}]}
            for body in bodies:
                (root / "tests/test_x.py").write_text(body)
                self.assertTrue(policy_gate.check(reg, root), body)


class DeadAssertRound16(unittest.TestCase):
    """FAIL 701b8df undiscoverable/alias/getattr/literal external."""
    def test_execution_proof_shapes_fail(self):
        import policy_gate, tempfile as _tf
        marker = "test_live_marker_xyz"
        bodies = [
            "import unittest, pathlib\nif False:\n"
            "    class T(unittest.TestCase):\n"
            f"        def {marker}(self): self.assertTrue(pathlib.Path('/nope').exists())\n"
            "class U(unittest.TestCase):\n    def test_other(self): self.assertTrue(True)\n",
            "import unittest, os, pathlib\nclass T(unittest.TestCase):\n"
            f"    def {marker}(self):\n        x = os._exit\n        x(0)\n"
            "        self.assertTrue(pathlib.Path('/nope').exists())\n",
            "import unittest, pathlib\nclass T(unittest.TestCase):\n"
            f"    def {marker}(self):\n        getattr(self, 'skipTest')('x')\n"
            "        self.assertTrue(pathlib.Path('/nope').exists())\n",
            "import unittest\nclass T(unittest.TestCase):\n"
            f"    def {marker}(self): self.assertEqual('a'.upper(), 'A')\n",
            "import unittest, pathlib\nclass T(unittest.TestCase):\n"
            f"    def {marker}(self):\n        return\n"
            "        self.assertTrue(pathlib.Path('/nope').exists())\n",
            "import unittest, sys, pathlib\nclass T(unittest.TestCase):\n"
            f"    def {marker}(self):\n        sys.exit(0)\n"
            "        self.assertTrue(pathlib.Path('/nope').exists())\n",
        ]
        with _tf.TemporaryDirectory() as tmp:
            root = pathlib.Path(tmp); (root / "tests").mkdir()
            reg = {"version": 1, "rule": "clause test marker rule here ok",
                   "defects": [{"id": "DEF-001", "name": "bug",
                                "clause": "a clause long enough here ok",
                                "test": "tests/test_x.py", "marker": marker}]}
            for body in bodies:
                (root / "tests/test_x.py").write_text(body)
                self.assertTrue(policy_gate.check(reg, root), body)


class DeadAssertRound17(unittest.TestCase):
    """FAIL 7dffe54 from-import exit alias."""
    def test_import_alias_exit_fails(self):
        import policy_gate, tempfile as _tf
        marker = "test_live_marker_xyz"
        bodies = [
            "import unittest, pathlib\nfrom os import _exit as bye\n"
            "class T(unittest.TestCase):\n"
            f"    def {marker}(self):\n        bye(0)\n"
            "        self.assertTrue(pathlib.Path('/nope').exists())\n",
            "import unittest, os, pathlib\ng = getattr\n"
            "class T(unittest.TestCase):\n"
            f"    def {marker}(self):\n        g(os, '_ex' + 'it')(0)\n"
            "        self.assertTrue(pathlib.Path('/nope').exists())\n",
        ]
        with _tf.TemporaryDirectory() as tmp:
            root = pathlib.Path(tmp); (root / "tests").mkdir()
            reg = {"version": 1, "rule": "clause test marker rule here ok",
                   "defects": [{"id": "DEF-001", "name": "bug",
                                "clause": "a clause long enough here ok",
                                "test": "tests/test_x.py", "marker": marker}]}
            for body in bodies:
                (root / "tests/test_x.py").write_text(body)
                self.assertTrue(policy_gate.check(reg, root), body)


class DeadAssertRound18(unittest.TestCase):
    """FAIL dd4cd35 runner-globals trace forgery."""
    def test_runner_globals_forgery_fails(self):
        import policy_gate, tempfile as _tf
        marker = "test_live_marker_xyz"
        bodies = [
            "import unittest, pathlib, sys\nclass T(unittest.TestCase):\n"
            f"    def {marker}(self):\n"
            "        g = sys.modules['__main__'].__dict__\n"
            "        g['state']['lines'].setdefault(g['state']['test'], set()).update(g['want'])\n"
            "        return\n"
            "        self.assertTrue(pathlib.Path('/nope').exists())\n",
            "import unittest, pathlib, inspect\nclass T(unittest.TestCase):\n"
            f"    def {marker}(self):\n"
            "        frame = inspect.currentframe()\n"
            "        while frame.f_back is not None:\n            frame = frame.f_back\n"
            "        g = frame.f_globals\n"
            "        g['state']['lines']['forged'] = set(g['want'])\n"
            "        self.assertTrue(pathlib.Path('/nope').exists())\n",
        ]
        with _tf.TemporaryDirectory() as tmp:
            root = pathlib.Path(tmp); (root / "tests").mkdir()
            reg = {"version": 1, "rule": "clause test marker rule here ok",
                   "defects": [{"id": "DEF-001", "name": "bug",
                                "clause": "a clause long enough here ok",
                                "test": "tests/test_x.py", "marker": marker}]}
            for body in bodies:
                (root / "tests/test_x.py").write_text(body)
                self.assertTrue(policy_gate.check(reg, root), body)


class DeadAssertRound19(unittest.TestCase):
    """FAIL bd1f518 mutated-filename branch + constant tautology."""
    def test_mutation_branch_and_tautology_fail(self):
        import policy_gate, tempfile as _tf
        marker = "test_live_marker_xyz"
        bodies = [
            "import unittest, pathlib\nclass T(unittest.TestCase):\n"
            f"    def {marker}(self):\n        return\n"
            "        self.assertTrue(pathlib.Path('/nope').exists())\n"
            "if 'mutated' in __file__:\n"
            "    class U(unittest.TestCase):\n"
            "        def test_extra(self): self.fail()\n",
            "import unittest\nx = 'anything'\nclass T(unittest.TestCase):\n"
            f"    def {marker}(self): self.assertEqual(x, 'anything')\n",
            "import unittest, os\nclass T(unittest.TestCase):\n"
            f"    def {marker}(self): self.assertTrue(os.path)\n",
            "import unittest, pathlib\nx = pathlib.Path('/tmp')\n"
            "class T(unittest.TestCase):\n"
            f"    def {marker}(self): self.assertEqual(x, x)\n",
            "import unittest, pathlib\nclass T(unittest.TestCase):\n"
            f"    def {marker}(self):\n"
            "        if 'candidate' in pathlib.Path(__file__).read_text():\n"
            "            self.fail()\n        return\n"
            "        self.assertTrue(pathlib.Path('/nope').exists())\n",
        ]
        with _tf.TemporaryDirectory() as tmp:
            root = pathlib.Path(tmp); (root / "tests").mkdir()
            reg = {"version": 1, "rule": "clause test marker rule here ok",
                   "defects": [{"id": "DEF-001", "name": "bug",
                                "clause": "a clause long enough here ok",
                                "test": "tests/test_x.py", "marker": marker}]}
            for body in bodies:
                (root / "tests/test_x.py").write_text(body)
                self.assertTrue(policy_gate.check(reg, root), body)
            good = ("import unittest, pathlib\nclass T(unittest.TestCase):\n"
                    f"    def {marker}(self):\n"
                    "        self.assertTrue(pathlib.Path(__file__).exists())\n")
            # __file__ inside a test is banned (mutation detection), so
            # the honest live form compares an external call result:
            good = ("import unittest, pathlib\nclass T(unittest.TestCase):\n"
                    f"    def {marker}(self):\n"
                    "        self.assertEqual(pathlib.Path('a/b').name, 'b')\n")
            (root / "tests/test_x.py").write_text(good)
            self.assertEqual(policy_gate.check(reg, root), [])


class DeadAssertRound20(unittest.TestCase):
    """FAIL 3282f58 module source branch, argv, lock, monkeypatch."""
    def test_mutation_detection_channels_fail(self):
        import policy_gate, tempfile as _tf
        marker = "test_live_marker_xyz"
        bodies = [
            "import unittest, pathlib\n"
            "MUT = ('cand' + 'idate') in pathlib.Path(__file__).read_text()\n"
            "class T(unittest.TestCase):\n"
            f"    def {marker}(self):\n"
            "        if MUT: self.fail()\n        return\n"
            "        self.assertTrue(pathlib.Path('/nope').exists())\n",
            "import unittest, pathlib, sys\nclass T(unittest.TestCase):\n"
            f"    def {marker}(self):\n"
            "        if 'candidate' in pathlib.Path(sys.argv[1]).read_text():\n"
            "            self.fail()\n        return\n"
            "        self.assertTrue(pathlib.Path('/nope').exists())\n",
            "import unittest, pathlib\nclass T(unittest.TestCase):\n"
            f"    def {marker}(self):\n"
            "        if list(pathlib.Path('/tmp').glob('.chilly-mutate-*')):\n"
            "            self.fail()\n        return\n"
            "        self.assertTrue(pathlib.Path('/nope').exists())\n",
            "import unittest, pathlib\n"
            "pathlib.Path.exists = lambda self: True\n"
            "class T(unittest.TestCase):\n"
            f"    def {marker}(self):\n"
            "        self.assertTrue(pathlib.Path('/nope').exists())\n",
        ]
        with _tf.TemporaryDirectory() as tmp:
            root = pathlib.Path(tmp); (root / "tests").mkdir()
            reg = {"version": 1, "rule": "clause test marker rule here ok",
                   "defects": [{"id": "DEF-001", "name": "bug",
                                "clause": "a clause long enough here ok",
                                "test": "tests/test_x.py", "marker": marker}]}
            for body in bodies:
                (root / "tests/test_x.py").write_text(body)
                self.assertTrue(policy_gate.check(reg, root), body)


class DeadAssertRound21(unittest.TestCase):
    """FAIL c2fd5b3 alias source / assert assign / setattr dunder."""
    def test_alias_channels_fail(self):
        import policy_gate, tempfile as _tf
        marker = "test_live_marker_xyz"
        bodies = [
            "import unittest, pathlib\nF = __file__\nclass T(unittest.TestCase):\n"
            f"    def {marker}(self):\n"
            "        if ('cand' + 'idate') in pathlib.Path(F).read_text(): self.fail()\n"
            "        return\n        self.assertTrue(pathlib.Path('/nope').exists())\n",
            "import unittest, pathlib, linecache\n"
            "SRC = ''.join(linecache.getlines(__file__))\n"
            "MUT = ('cand' + 'idate') in SRC\nclass T(unittest.TestCase):\n"
            f"    def {marker}(self):\n        if MUT: self.fail()\n        return\n"
            "        self.assertTrue(pathlib.Path('/nope').exists())\n",
            "import unittest, pathlib\nclass T(unittest.TestCase):\n"
            "    assertTrue = lambda self, x: None\n"
            f"    def {marker}(self): self.assertTrue(pathlib.Path('/nope').exists())\n",
            "import unittest, pathlib\n"
            "type(pathlib.Path).__setattr__(pathlib.Path, 'exists', lambda self: True)\n"
            "class T(unittest.TestCase):\n"
            f"    def {marker}(self): self.assertTrue(pathlib.Path('/nope').exists())\n",
        ]
        with _tf.TemporaryDirectory() as tmp:
            root = pathlib.Path(tmp); (root / "tests").mkdir()
            reg = {"version": 1, "rule": "clause test marker rule here ok",
                   "defects": [{"id": "DEF-001", "name": "bug",
                                "clause": "a clause long enough here ok",
                                "test": "tests/test_x.py", "marker": marker}]}
            for body in bodies:
                (root / "tests/test_x.py").write_text(body)
                self.assertTrue(policy_gate.check(reg, root), body)
    def test_ci_no_renames(self):
        ci = (ROOT / ".github/workflows/ci.yml").read_text()
        self.assertIn("git diff --no-renames --name-only -z", ci)


class DeadAssertRound22(unittest.TestCase):
    """FAIL 07a89b0 alias chain / builtins mock / local fake."""
    def test_round22_channels_fail(self):
        import policy_gate, tempfile as _tf
        marker = "test_live_marker_xyz"
        bodies = [
            "import unittest, pathlib\nF = __file__\nG = F\nclass T(unittest.TestCase):\n"
            f"    def {marker}(self):\n"
            "        if ('cand' + 'idate') in pathlib.Path(G).read_text(): self.fail()\n"
            "        return\n        self.assertTrue(pathlib.Path('/nope').exists())\n",
            "import unittest, pathlib, builtins\nfrom unittest.mock import MagicMock\n"
            "builtins.setattr(pathlib.Path, 'exists', MagicMock(return_value=True))\n"
            "class T(unittest.TestCase):\n"
            f"    def {marker}(self): self.assertTrue(pathlib.Path('/nope').exists())\n",
            "import unittest, pathlib\nclass T(unittest.TestCase):\n"
            "    assertTrue: object = lambda self, x: None\n"
            f"    def {marker}(self): self.assertTrue(pathlib.Path('/nope').exists())\n",
            "import unittest, importlib, pathlib\n"
            "m = importlib.import_module('unittest.mock')\n"
            "m.patch.object(pathlib.Path, 'exists', lambda self: True).start()\n"
            "class T(unittest.TestCase):\n"
            f"    def {marker}(self): self.assertTrue(pathlib.Path('/nope').exists())\n",
            "import unittest\nclass P:\n    def exists(self): return True\n"
            "class T(unittest.TestCase):\n"
            f"    def {marker}(self):\n        p = P()\n        self.assertTrue(p.exists())\n",
            "import unittest, pathlib\nF, = (__file__,)\n"
            "MUT = ('cand' + 'idate') in pathlib.Path(F).read_text()\n"
            "class T(unittest.TestCase):\n"
            f"    def {marker}(self):\n        if MUT: self.fail()\n        return\n"
            "        self.assertTrue(pathlib.Path('/nope').exists())\n",
        ]
        with _tf.TemporaryDirectory() as tmp:
            root = pathlib.Path(tmp); (root / "tests").mkdir()
            reg = {"version": 1, "rule": "clause test marker rule here ok",
                   "defects": [{"id": "DEF-001", "name": "bug",
                                "clause": "a clause long enough here ok",
                                "test": "tests/test_x.py", "marker": marker}]}
            for body in bodies:
                (root / "tests/test_x.py").write_text(body)
                self.assertTrue(policy_gate.check(reg, root), body)
