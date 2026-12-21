import hashlib, json, pathlib, struct, subprocess, sys, tempfile, unittest, zlib
ROOT = pathlib.Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / "scripts/factory"))
import screenshot_report as sr

def png(w, h, rgb):
    def chunk(t, d):
        c = struct.pack(">I", len(d)) + t + d
        return c + struct.pack(">I", zlib.crc32(t + d) & 0xffffffff)
    raw = b"".join(b"\x00" + bytes(rgb) * w for _ in range(h))
    return (b"\x89PNG\r\n\x1a\n" + chunk(b"IHDR", struct.pack(">IIBBBBB", w, h, 8, 2, 0, 0, 0))
            + chunk(b"IDAT", zlib.compress(raw)) + chunk(b"IEND", b""))

class T(unittest.TestCase):
    def setUp(self):
        self.d = pathlib.Path(tempfile.mkdtemp())
        self.sizes = {"desktop-light": (8, 6), "desktop-dark": (8, 6),
                      "mobile-light": (4, 6), "mobile-dark": (4, 6)}
        for i, (v, (w, h)) in enumerate(self.sizes.items()):
            (self.d / f"{v}.png").write_bytes(png(w, h, (i * 40, 10, 20)))
    def test_record_manifest_hash_dimensions(self):
        m = sr.record(self.d)
        self.assertEqual(m["mode"], "report-only"); self.assertFalse(m["blocking"])
        for v, (w, h) in self.sizes.items():
            e = m["views"][v]; data = (self.d / f"{v}.png").read_bytes()
            self.assertEqual(e["state"], "recorded")
            self.assertEqual(e["sha256"], hashlib.sha256(data).hexdigest())
            self.assertEqual((e["width"], e["height"], e["bytes"]), (w, h, len(data)))
        self.assertEqual(len({m["views"][v]["sha256"] for v in sr.VIEWS}), 4)
        self.assertEqual(m["duplicate_hashes"], [])
    def test_fake_truncated_corrupt_unknown(self):
        (self.d / "desktop-light.png").write_bytes(b"not a png at all")
        good = png(4, 4, (1, 2, 3)); (self.d / "mobile-light.png").write_bytes(good[:20])
        bad = bytearray(png(4, 4, (9, 9, 9))); bad[-5] ^= 0xff
        (self.d / "mobile-dark.png").write_bytes(bytes(bad))
        (self.d / "desktop-dark.png").unlink()
        m = sr.record(self.d)
        for v in sr.VIEWS:
            self.assertEqual(m["views"][v]["state"], "unknown", v)
            self.assertNotIn("sha256", m["views"][v])
    def test_same_image_four_views_flagged(self):
        for v in sr.VIEWS: (self.d / f"{v}.png").write_bytes(png(4, 4, (7, 7, 7)))
        m = sr.record(self.d)
        self.assertEqual(len(m["duplicate_hashes"]), 1)
        self.assertEqual(sorted(m["duplicate_hashes"][0]["views"]), sorted(sr.VIEWS))
    def test_compare_same_changed_dimension(self):
        base = sr.record(self.d)
        r = sr.compare(base, sr.record(self.d))
        self.assertEqual(r["summary"], {"same": 4, "changed": 0, "unknown": 0})
        self.assertFalse(r["blocking"])
        (self.d / "mobile-light.png").write_bytes(png(4, 6, (99, 0, 0)))
        (self.d / "desktop-dark.png").write_bytes(png(9, 6, (40, 10, 20)))
        r = sr.compare(base, sr.record(self.d))
        self.assertEqual(r["views"]["mobile-light"]["state"], "changed")
        self.assertFalse(r["views"]["mobile-light"]["dimension_changed"])
        self.assertEqual(r["views"]["desktop-dark"]["state"], "changed")
        self.assertTrue(r["views"]["desktop-dark"]["dimension_changed"])
        self.assertEqual(r["summary"], {"same": 2, "changed": 2, "unknown": 0})
    def test_unknown_never_same(self):
        base = sr.record(self.d)
        unknown = {"views": {v: {"state": "unknown"} for v in sr.VIEWS}}
        for b, c in [(unknown, base), (base, unknown), (None, base), (base, None), ({}, {})]:
            r = sr.compare(b, c)
            self.assertEqual(r["summary"], {"same": 0, "changed": 0, "unknown": 4})
        tampered = json.loads(json.dumps(base))
        tampered["views"]["mobile-dark"]["sha256"] = "0" * 64
        r = sr.compare(base, sr.verify(tampered, self.d))
        self.assertEqual(r["views"]["mobile-dark"]["state"], "unknown")
        traversal = json.loads(json.dumps(base))
        traversal["views"]["mobile-dark"]["file"] = "../mobile-dark.png"
        self.assertEqual(sr.verify(traversal, self.d)["views"]["mobile-dark"]["state"], "unknown")
    def test_repo_baseline_unknown_and_ci_guard(self):
        base = json.loads((ROOT / "design/screenshot-baseline.json").read_text())
        r = sr.compare(base, sr.record(self.d))
        self.assertEqual(r["summary"], {"same": 0, "changed": 0, "unknown": 4})
        ci = (ROOT / ".github/workflows/ci.yml").read_text()
        self.assertIn("screenshot-baseline", ci); self.assertIn("policy-approved", ci)
        self.assertTrue(sr.baseline_change(["design/screenshot-baseline.json"], [])["silent_change"])
        self.assertFalse(sr.baseline_change(
            ["design/screenshot-baseline.json"], ["policy-approved"])["silent_change"])
        self.assertFalse(sr.baseline_change(["tests/x.py"], [])["silent_change"])
    def test_cli_report_only_exit_zero_on_bad_data(self):
        for args in [["--current-dir", str(self.d)], ["--current-dir", "/nonexistent-27"],
                     ["--baseline", "/nonexistent-27.json", "--current-dir", str(self.d)], []]:
            p = subprocess.run([sys.executable, str(ROOT / "scripts/factory/screenshot_report.py"), *args],
                               capture_output=True, text=True)
            self.assertEqual(p.returncode, 0, args)
            self.assertFalse(json.loads(p.stdout)["blocking"])
if __name__ == "__main__": unittest.main()
