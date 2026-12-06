from __future__ import annotations

import importlib.util
import json
import pathlib
import tempfile
import unittest

HERE = pathlib.Path(__file__).resolve().parent
spec = importlib.util.spec_from_file_location("release_manifest", HERE.parent / "release_manifest.py")
rm = importlib.util.module_from_spec(spec)
spec.loader.exec_module(rm)

COMMIT = "a" * 40
APP = "ghcr.io/182marco/foodsy@sha256:" + "b" * 64


class ManifestTest(unittest.TestCase):
    def test_create_is_valid(self):
        manifest = rm.create(COMMIT, APP)
        self.assertEqual(rm.problems(manifest), [])
        self.assertEqual(manifest, {"schema": rm.SCHEMA, "commit": COMMIT, "app": APP})

    def test_refuses_tag_instead_of_digest(self):
        with self.assertRaises(ValueError):
            rm.create(COMMIT, "ghcr.io/182marco/foodsy:sha-" + COMMIT)

    def test_refuses_other_registry_or_owner(self):
        with self.assertRaises(ValueError):
            rm.create(COMMIT, "docker.io/someone/foodsy@sha256:" + "b" * 64)

    def test_refuses_short_or_uppercase_commit(self):
        self.assertTrue(rm.problems({"schema": rm.SCHEMA, "commit": "ABC", "app": APP}))
        self.assertTrue(rm.problems({"schema": rm.SCHEMA, "commit": "A" * 40, "app": APP}))

    def test_refuses_extra_keys_and_wrong_schema(self):
        errors = rm.problems({"schema": "x", "commit": COMMIT, "app": APP, "extra": 1})
        self.assertTrue(any("keys" in e for e in errors))
        self.assertTrue(any("schema" in e for e in errors))

    def test_refuses_non_object(self):
        self.assertTrue(rm.problems(["not", "an", "object"]))

    def test_cli_field_and_validate(self):
        with tempfile.TemporaryDirectory() as tmp:
            path = pathlib.Path(tmp) / "release.json"
            self.assertEqual(rm.main(["create", "--commit", COMMIT, "--app", APP, "--out", str(path)]), 0)
            self.assertEqual(json.loads(path.read_text())["app"], APP)
            self.assertEqual(rm.main(["validate", str(path)]), 0)
            self.assertEqual(rm.main(["field", str(path), "app"]), 0)

    def test_cli_field_refuses_invalid_file(self):
        with tempfile.TemporaryDirectory() as tmp:
            path = pathlib.Path(tmp) / "bad.json"
            path.write_text(json.dumps({"schema": rm.SCHEMA, "commit": "x", "app": "y"}))
            self.assertEqual(rm.main(["field", str(path), "app"]), 1)
            self.assertEqual(rm.main(["validate", str(path)]), 1)


if __name__ == "__main__":
    unittest.main()
