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
NAMES = ["lib_foodsy", "pg_backup", "pg_restore_check", "pg_restore_live", "pg_agent_roles", "pg_monitor"]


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
        return subprocess.run(["bash", str(SCRIPTS / f"{name}.sh"), *args], env=self.env, stdin=subprocess.DEVNULL, capture_output=True, text=True, timeout=60)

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

    # ---- the emergency restore: a fake docker that records the calls and can be told to fail at one of them
    def restore(self, *args, fail_on="@never@", views="", lock=True):
        fake = self.bin / "docker"
        fake.write_text("""#!/bin/bash
echo "$*" >> "%s"
case "$*" in *pg_restore*|*" psql "*) [ -t 0 ] || cat >/dev/null ;; esac
case "$*" in *"%s"*) exit 1 ;; esac
case "$*" in
  *"agent:roles --sql"*) for i in 1 2 3 4 5 6 7 8 9 10 11 12; do echo "SELECT $i;"; done ;;
  *"is owned by"*) printf '%%s' "%s" ;;
esac
exit 0
""" % (self.calls, fail_on, views))
        (self.foodsy / "docker-compose.prod.yml").write_text("services: {}\n")
        flock = self.bin / "flock"
        flock.write_text("#!/bin/sh\nexit %d\n" % (0 if lock else 1))
        flock.chmod(0o755)
        dump = pathlib.Path(self.tmp.name) / "foodsy-pg-x.dump"
        dump.write_bytes(b"dump")
        import hashlib
        pathlib.Path(f"{dump}.sha256").write_text(f"{hashlib.sha256(b'dump').hexdigest()}  {dump.name}\n")
        return self.run_script("pg_restore_live", str(dump), *args)

    def assertClosed(self, r):
        self.assertNotEqual(r.returncode, 0, r.stdout)
        self.assertIn("THE SITE STAYS CLOSED", r.stderr)
        self.assertNotIn(" start ", self.docker_calls())
        self.assertTrue((self.foodsy / "MAINTENANCE").exists())

    def test_the_restore_changes_nothing_without_apply(self):
        r = self.restore()
        self.assertEqual(r.returncode, 0, r.stderr)
        self.assertEqual(self.docker_calls(), "")
        self.assertFalse((self.foodsy / "MAINTENANCE").exists())

    def test_the_restore_keeps_the_owners_and_opens_the_site_last(self):
        r = self.restore("--apply")
        self.assertEqual(r.returncode, 0, r.stderr)
        calls = self.docker_calls()
        self.assertNotIn("--no-owner", calls)
        self.assertNotIn("DROP DATABASE IF EXISTS foodsy ", calls)
        order = [calls.index(x) for x in ("stop app", "pg_restore -U", "RENAME TO foodsy;", "migrate --force", "agent:install --skip-roles", "foodsy:agent:check", "start app")]
        self.assertEqual(order, sorted(order))
        self.assertLess(calls.index("RENAME TO foodsy;"), calls.rindex("agent:roles --sql"))
        self.assertFalse((self.foodsy / "MAINTENANCE").exists())

    def test_the_site_stays_closed_when_any_step_of_the_restore_fails(self):
        for step in ("pg_restore -U", "RENAME TO foodsy;", "agent:roles --sql", "migrate --force", "agent:install", "foodsy:agent:check"):
            with self.subTest(step):
                self.calls.unlink(missing_ok=True)
                self.assertClosed(self.restore("--apply", fail_on=step))

    def test_the_site_stays_closed_when_a_view_belongs_to_a_superuser(self):
        r = self.restore("--apply", views="agent.biz_orders is owned by foodsy_admin")
        self.assertClosed(r)
        self.assertIn("agent.biz_orders is owned by foodsy_admin", r.stderr)

    def test_a_pause_that_was_there_before_the_restore_stays(self):
        (self.foodsy / "MAINTENANCE").write_text("")
        self.assertEqual(self.restore("--apply").returncode, 0)
        self.assertTrue((self.foodsy / "MAINTENANCE").exists())

    def test_the_restore_does_nothing_while_a_release_is_in_progress(self):
        r = self.restore("--apply", lock=False)
        self.assertNotEqual(r.returncode, 0)
        self.assertEqual(self.docker_calls(), "")

    def test_a_damaged_dump_is_refused_before_the_site_is_closed(self):
        self.restore()
        (pathlib.Path(self.tmp.name) / "foodsy-pg-x.dump").write_bytes(b"other")
        r = self.run_script("pg_restore_live", str(pathlib.Path(self.tmp.name) / "foodsy-pg-x.dump"), "--apply")
        self.assertIn("checksum", r.stderr)
        self.assertEqual(self.docker_calls(), "")

    def test_no_script_restores_without_the_owners(self):
        for f in SCRIPTS.glob("*.sh"):
            for line in f.read_text().splitlines():
                if not line.lstrip().startswith("#"):
                    self.assertNotIn("--no-owner", line, f.name)


if __name__ == "__main__":
    unittest.main()
