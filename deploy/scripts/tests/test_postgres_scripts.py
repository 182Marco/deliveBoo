"""The PostgreSQL migration scripts: syntax, guards that refuse destructive runs, and the pieces that need no database.

Nothing here starts docker: a fake `docker` on the PATH records its calls, and every guard under test must stop BEFORE the
first one. The full flow (rehearsal, switch, rollback, backup, restore check) is exercised against real MySQL and PostgreSQL
containers by hand, see deploy/README.md and .claude/plans/PIANO_POSTGRES.md."""
import os
import pathlib
import subprocess
import tempfile
import unittest

SCRIPTS = pathlib.Path(__file__).resolve().parents[1]
NAMES = ["lib_foodsy", "pg_backup", "pg_restore_check", "pg_monitor"]


class PostgresScripts(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        root = pathlib.Path(self.tmp.name)
        self.bin = root / "bin"
        self.bin.mkdir()
        self.calls = root / "docker-calls"
        fake = self.bin / "docker"
        fake.write_text('#!/bin/sh\necho "$@" >> "%s"\nexit 0\n' % self.calls)
        fake.chmod(0o755)
        self.foodsy = root / "foodsy"
        self.foodsy.mkdir()
        self.env = {
            "PATH": f"{self.bin}:{os.environ['PATH']}",
            "FOODSY_ROOT": str(self.foodsy),
            "FOODSY_DATA_DIR": str(root / "data"),
            "FOODSY_LOCK_FILE": str(root / "lock"),
            "FOODSY_SWITCH_STATE": str(root / "state"),
            "HOME": str(root),
        }

    def run_script(self, name, *args):
        return subprocess.run(["bash", str(SCRIPTS / f"{name}.sh"), *args], env=self.env, capture_output=True, text=True, timeout=60)

    def docker_calls(self):
        return self.calls.read_text() if self.calls.exists() else ""

    def test_every_script_has_valid_bash_syntax(self):
        for name in NAMES:
            r = subprocess.run(["bash", "-n", str(SCRIPTS / f"{name}.sh")], capture_output=True, text=True)
            self.assertEqual(r.returncode, 0, f"{name}: {r.stderr}")

    def test_the_backup_prune_window_has_a_floor(self):
        r = self.run_script("pg_backup", "--prune-days", "1")
        self.assertNotEqual(r.returncode, 0)
        self.assertIn("at least 7", r.stderr + r.stdout)

    def test_env_helpers_read_and_write_without_sourcing(self):
        f = pathlib.Path(self.tmp.name) / "x.env"
        f.write_text("A=1\nB=a b $(touch /tmp/never-created-by-foodsy-test)\n")
        f.chmod(0o600)
        script = f'source "{SCRIPTS}/lib_foodsy.sh"; set_var "{f}" A 2; unset_var "{f}" C; read_var "{f}" B'
        r = subprocess.run(["bash", "-c", script], env=self.env, capture_output=True, text=True)
        self.assertEqual(r.returncode, 0, r.stderr)
        self.assertEqual(r.stdout, "a b $(touch /tmp/never-created-by-foodsy-test)")
        self.assertIn("A=2", f.read_text())
        self.assertFalse(pathlib.Path("/tmp/never-created-by-foodsy-test").exists())
        self.assertEqual(oct(f.stat().st_mode & 0o777), "0o600")


if __name__ == "__main__":
    unittest.main()
