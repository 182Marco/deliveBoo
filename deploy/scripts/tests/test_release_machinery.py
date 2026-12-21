"""systemd units, the installer, the locked compose wrapper and the shared lock of the release machinery.

No Docker, no systemd, no VM: a fake `docker` and a fake `systemctl` record their calls."""

from __future__ import annotations

import configparser
import contextlib
import fcntl
import os
import pathlib
import re
import shutil
import subprocess
import tempfile
import unittest

HERE = pathlib.Path(__file__).resolve().parent
SCRIPTS = HERE.parent
HOST = SCRIPTS.parent / "host"


def unit(name):
    parser = configparser.ConfigParser(strict=False, interpolation=None)
    parser.optionxform = str
    parser.read(HOST / name)
    return parser


@contextlib.contextmanager
def hold_lock(path):
    handle = open(path, "w")
    fcntl.flock(handle, fcntl.LOCK_EX | fcntl.LOCK_NB)
    try:
        yield
    finally:
        fcntl.flock(handle, fcntl.LOCK_UN)
        handle.close()


class SystemdUnits(unittest.TestCase):
    def test_timer_fires_every_five_minutes_and_survives_reboots_and_downtime(self):
        timer = unit("foodsy-release.timer")
        self.assertEqual(timer["Timer"]["Unit"], "foodsy-release.service")
        self.assertEqual(timer["Timer"]["OnCalendar"], "*:0/5")  # wall clock: independent of how the last run ended
        self.assertEqual(timer["Timer"]["Persistent"], "true")  # catches up after a downtime
        self.assertIn("OnBootSec", timer["Timer"])
        self.assertEqual(timer["Install"]["WantedBy"], "timers.target")  # `enable` makes it come back after a reboot
        # monotonic-after-last-run triggers depend on the service's outcome: not used
        self.assertNotIn("OnUnitActiveSec", timer["Timer"])
        self.assertNotIn("OnUnitInactiveSec", timer["Timer"])

    def test_nothing_in_the_units_can_stop_the_timer(self):
        for name in ("foodsy-release.service", "foodsy-release.timer"):
            text = "\n".join(l for l in (HOST / name).read_text().splitlines() if not l.lstrip().startswith("#"))
            for forbidden in ("Conflicts=", "ExecStop", "OnFailure", "systemctl stop", "systemctl disable", "BindsTo", "PartOf"):
                self.assertNotIn(forbidden, text, f"{name}: {forbidden}")

    def test_service_is_a_oneshot_that_never_restarts_and_never_hits_the_start_limit(self):
        service = unit("foodsy-release.service")
        self.assertEqual(service["Service"]["Type"], "oneshot")
        self.assertEqual(service["Service"]["Restart"], "no")
        self.assertEqual(service["Service"]["ExecStart"], "/srv/foodsy/pull_release.sh")
        self.assertEqual(service["Unit"]["StartLimitIntervalSec"], "0")
        self.assertEqual(unit("foodsy-release.timer")["Unit"]["StartLimitIntervalSec"], "0")
        # a restart of docker.service must not kill a deploy half-way
        self.assertNotIn("Requires", service["Unit"])
        self.assertEqual(service["Unit"]["Wants"], "docker.service")

    def test_service_timeout_covers_the_worst_case_of_the_script(self):
        # worst case: every attempt waits the whole removal window, the last one then waits for the health check; twice (release + rollback)
        service = unit("foodsy-release.service")
        text = (SCRIPTS / "pull_release.sh").read_text()

        def default(name):
            return int(re.search(rf'{name}="\$\{{FOODSY_{name}:-(\d+)\}}"', text).group(1))

        wait, removal, attempts, pause = default("WAIT_TIMEOUT"), default("REMOVAL_WAIT"), default("UP_ATTEMPTS"), default("RETRY_PAUSE")
        one_up = attempts * removal + (attempts - 1) * pause + wait
        self.assertGreater(int(service["Service"]["TimeoutStartSec"]), 2 * one_up)

    def test_units_pass_systemd_analyze_verify_when_it_is_available(self):
        analyze = shutil.which("systemd-analyze")
        if not analyze:
            self.skipTest("systemd-analyze is not installed here (run in a container with systemd, see deploy/README.md)")
        tmp = pathlib.Path(tempfile.mkdtemp())
        self.addCleanup(shutil.rmtree, tmp, True)
        for name in ("foodsy-release.service", "foodsy-release.timer"):
            shutil.copy(HOST / name, tmp / name)
        r = subprocess.run([analyze, "verify", str(tmp / "foodsy-release.timer"), str(tmp / "foodsy-release.service")], capture_output=True, text=True)
        # the only acceptable complaint is the absent script on this machine
        problems = [l for l in (r.stdout + r.stderr).splitlines() if l.strip() and "/srv/foodsy/pull_release.sh" not in l and "docker.service" not in l and "network-online" not in l]
        self.assertEqual(problems, [], r.stdout + r.stderr)

    def test_calendar_expression_is_every_five_minutes(self):
        analyze = shutil.which("systemd-analyze")
        if not analyze:
            self.skipTest("systemd-analyze is not installed here")
        r = subprocess.run([analyze, "calendar", "--iterations=3", "*:0/5"], capture_output=True, text=True)
        self.assertEqual(r.returncode, 0, r.stderr)
        minutes = [int(m) for m in re.findall(r"Next elapse: .*? \d\d:(\d\d):00|Iteration #\d: .*? \d\d:(\d\d):00", r.stdout) for m in m if m]
        self.assertEqual(len(minutes), 3, r.stdout)
        self.assertTrue(all(m % 5 == 0 for m in minutes), r.stdout)

    def test_every_installed_script_has_valid_bash_syntax(self):
        for name in ("pull_release.sh", "foodsy_compose.sh", "install_release_units.sh", "pg_monitor.sh"):
            r = subprocess.run(["bash", "-n", str(SCRIPTS / name)], capture_output=True, text=True)
            self.assertEqual(r.returncode, 0, f"{name}: {r.stderr}")


class Installer(unittest.TestCase):
    def setUp(self):
        self.tmp = pathlib.Path(tempfile.mkdtemp())
        self.addCleanup(shutil.rmtree, self.tmp, True)
        self.state = self.tmp / "foodsy"
        self.units = self.tmp / "units"
        self.state.mkdir()
        self.units.mkdir()
        (self.state / "deploy.env").write_text("APP_IMAGE=x\nDB_PASSWORD=secret\n")
        self.calls = self.tmp / "systemctl.log"
        self.bin = self.tmp / "bin"
        self.bin.mkdir()
        fake = self.bin / "systemctl"
        fake.write_text(
            '#!/bin/sh\necho "$*" >> "%s"\n'
            'case "$1" in is-enabled) echo "${FAKE_ENABLED:-enabled}" ;; is-active) echo "${FAKE_ACTIVE:-active}" ;; esac\n'
            'exit 0\n' % self.calls
        )
        fake.chmod(0o755)

    def run_install(self, *args, **extra):
        env = {
            "PATH": f"{self.bin}:{os.environ['PATH']}",
            "FOODSY_STATE_DIR": str(self.state),
            "FOODSY_UNIT_DIR": str(self.units),
            "FOODSY_SYSTEMCTL": str(self.bin / "systemctl"),
            "FOODSY_LOCK_FILE": str(self.tmp / "lock"),
            "FOODSY_LOCK_WAIT": "1",
            "FOODSY_REQUIRE_CLEAN": "0",
        }
        env.update(extra)
        return subprocess.run(["bash", str(SCRIPTS / "install_release_units.sh"), *args], env=env, capture_output=True, text=True)

    def test_dry_run_changes_nothing(self):
        r = self.run_install()
        self.assertEqual(r.returncode, 0, r.stdout + r.stderr)
        self.assertEqual(list(self.units.iterdir()), [])
        self.assertFalse((self.state / "pull_release.sh").exists())
        self.assertFalse(self.calls.exists())
        self.assertIn("dry run", r.stdout)

    def test_apply_installs_enables_and_starts_the_timer_without_touching_secrets(self):
        before = (self.state / "deploy.env").read_text()
        r = self.run_install("--apply")
        self.assertEqual(r.returncode, 0, r.stdout + r.stderr)
        for name in ("foodsy-release.service", "foodsy-release.timer"):
            self.assertEqual((self.units / name).read_text(), (HOST / name).read_text())
        self.assertTrue(os.access(self.state / "pull_release.sh", os.X_OK))
        self.assertTrue(os.access(self.state / "foodsy_compose.sh", os.X_OK))
        self.assertTrue((self.state / "release_manifest.py").exists())
        log = self.calls.read_text()
        self.assertIn("daemon-reload", log)
        self.assertIn("enable foodsy-release.timer", log)
        self.assertIn("restart foodsy-release.timer", log)  # an active timer only picks up new timings when restarted
        self.assertLess(log.index("daemon-reload"), log.index("restart foodsy-release.timer"))
        self.assertEqual((self.state / "deploy.env").read_text(), before)
        self.assertEqual(sorted(p.name for p in self.state.iterdir() if p.name.startswith(".")), [])

    def test_apply_fails_loudly_when_the_timer_is_not_active_afterwards(self):
        r = self.run_install("--apply", FAKE_ACTIVE="inactive")
        self.assertNotEqual(r.returncode, 0)
        self.assertIn("not enabled and active", r.stderr)

    def test_apply_is_idempotent(self):
        self.assertEqual(self.run_install("--apply").returncode, 0)
        self.assertEqual(self.run_install("--apply").returncode, 0)

    def test_a_running_deploy_blocks_the_installation_and_nothing_is_swapped(self):
        with hold_lock(self.tmp / "lock"):
            r = self.run_install("--apply")
        self.assertNotEqual(r.returncode, 0)
        self.assertIn("nothing installed", r.stderr)
        self.assertEqual(list(self.units.iterdir()), [])
        self.assertFalse((self.state / "pull_release.sh").exists())

    def test_scripts_are_installed_before_the_units_and_the_lock_is_released(self):
        self.assertEqual(self.run_install("--apply").returncode, 0)
        with hold_lock(self.tmp / "lock"):
            pass
        text = (SCRIPTS / "install_release_units.sh").read_text()
        self.assertLess(text.index('put "$HERE/pull_release.sh"'), text.index('put "$REPO_HOST/foodsy-release.timer"'))

    def test_dry_run_leaves_no_pycache_in_the_checkout(self):
        before = set(SCRIPTS.rglob("__pycache__"))
        self.run_install()
        self.assertEqual(set(SCRIPTS.rglob("__pycache__")), before)

    @unittest.skipUnless(shutil.which("git"), "git is not installed")
    def test_a_checkout_with_local_changes_is_refused(self):
        repo = self.tmp / "repo"
        shutil.copytree(SCRIPTS.parent, repo / "deploy", ignore=shutil.ignore_patterns("__pycache__", "tests"))
        git = lambda *a: subprocess.run(["git", "-C", str(repo), "-c", "user.email=t@t", "-c", "user.name=t", *a], capture_output=True, check=True)
        git("init", "-q")
        git("add", "-A")
        git("commit", "-qm", "x")
        script = repo / "deploy" / "scripts" / "install_release_units.sh"
        env = {"PATH": f"{self.bin}:{os.environ['PATH']}", "FOODSY_STATE_DIR": str(self.state), "FOODSY_UNIT_DIR": str(self.units),
               "FOODSY_SYSTEMCTL": str(self.bin / "systemctl"), "FOODSY_LOCK_FILE": str(self.tmp / "lock")}
        clean = subprocess.run(["bash", str(script)], env=env, capture_output=True, text=True)
        self.assertEqual(clean.returncode, 0, clean.stderr)
        self.assertIn("installing commit", clean.stdout)
        (repo / "deploy" / "scripts" / "pull_release.sh").write_text("# edited\n")
        dirty = subprocess.run(["bash", str(script)], env=env, capture_output=True, text=True)
        self.assertNotEqual(dirty.returncode, 0)
        self.assertIn("local changes", dirty.stderr)

    def test_unknown_argument_is_refused(self):
        self.assertNotEqual(self.run_install("--force").returncode, 0)


class ComposeWrapper(unittest.TestCase):
    def setUp(self):
        self.tmp = pathlib.Path(tempfile.mkdtemp())
        self.addCleanup(shutil.rmtree, self.tmp, True)
        self.log = self.tmp / "docker.log"
        bin_dir = self.tmp / "bin"
        bin_dir.mkdir()
        fake = bin_dir / "docker"
        fake.write_text('#!/bin/sh\necho "$*" >> "%s"\n' % self.log)
        fake.chmod(0o755)
        self.root = self.tmp / "foodsy"
        self.root.mkdir()
        (self.root / "docker-compose.prod.yml").write_text("# c\n")
        (self.root / "deploy.env").write_text("")
        self.env = {
            "PATH": f"{bin_dir}:{os.environ['PATH']}",
            "FOODSY_ROOT": str(self.root),
            "FOODSY_LOCK_FILE": str(self.tmp / "lock"),
            "FOODSY_LOCK_WAIT": "1",
        }

    def run_wrapper(self, *args):
        return subprocess.run(["bash", str(SCRIPTS / "foodsy_compose.sh"), *args], env=self.env, capture_output=True, text=True)

    def calls(self):
        return self.log.read_text() if self.log.exists() else ""

    def test_up_runs_with_the_project_and_the_files_of_the_release_script(self):
        r = self.run_wrapper("up", "-d", "--wait")
        self.assertEqual(r.returncode, 0, r.stderr)
        self.assertIn(f"compose -p foodsy -f {self.root}/docker-compose.prod.yml --env-file {self.root}/deploy.env up -d --wait", self.calls())

    def test_a_running_release_blocks_a_manual_up_and_nothing_is_run(self):
        with hold_lock(self.tmp / "lock"):
            r = self.run_wrapper("up", "-d")
        self.assertNotEqual(r.returncode, 0)
        self.assertIn("nothing done", r.stderr)
        self.assertEqual(self.calls(), "")

    def test_read_only_commands_never_wait_for_the_lock(self):
        with hold_lock(self.tmp / "lock"):
            for sub in ("ps", "logs", "config"):
                self.assertEqual(self.run_wrapper(sub).returncode, 0, sub)
        self.assertEqual(len(self.calls().splitlines()), 3)

    def test_destructive_forms_are_refused_before_any_docker_call(self):
        for args in (("down",), ("down", "-v"), ("up", "-d", "--remove-orphans"), ("rm", "-f", "app"), ("rm", "--force", "app"), ("rm", "-v", "app"),
                     ("--profile", "pg", "down")):
            r = self.run_wrapper(*args)
            self.assertNotEqual(r.returncode, 0, args)
            self.assertIn("refused", r.stderr, args)
        self.assertEqual(self.calls(), "")

    def test_exec_is_never_blocked_and_its_own_options_are_not_judged(self):
        # maintenance needs these while a release or the 30-minute cron holds the lock; `-v` here belongs to php/psql
        with hold_lock(self.tmp / "lock"):
            for args in (("exec", "-T", "app", "php", "-v"), ("exec", "-T", "app", "php", "artisan", "migrate:status"),
                         ("exec", "-T", "pg", "psql", "-v", "ON_ERROR_STOP=1", "-c", "select 1")):
                self.assertEqual(self.run_wrapper(*args).returncode, 0, args)
        self.assertEqual(len(self.calls().splitlines()), 3)

    def test_global_options_with_a_value_do_not_hide_the_subcommand(self):
        with hold_lock(self.tmp / "lock"):
            self.assertEqual(self.run_wrapper("--profile", "pg", "ps").returncode, 0)
            blocked = self.run_wrapper("--profile", "pg", "up", "-d")
        self.assertNotEqual(blocked.returncode, 0)
        self.assertIn("nothing done", blocked.stderr)

    def test_stop_needs_the_maintenance_pause_first(self):
        for sub in ("stop", "kill", "pause"):
            r = self.run_wrapper(sub, "app")
            self.assertNotEqual(r.returncode, 0, sub)
            self.assertIn("touch", r.stderr)
        self.assertEqual(self.calls(), "")
        (self.root / "MAINTENANCE").write_text("")
        self.assertEqual(self.run_wrapper("stop", "app").returncode, 0)
        self.assertIn("stop app", self.calls())

    def test_the_lock_is_held_while_the_command_runs(self):
        probe = self.tmp / "probe.txt"
        fake = self.tmp / "bin" / "docker"
        fake.write_text('#!/bin/sh\nflock -n "%s" true && echo FREE >> "%s" || echo HELD >> "%s"\n' % (self.tmp / "lock", probe, probe))
        self.assertEqual(self.run_wrapper("up", "-d").returncode, 0)
        self.assertEqual(probe.read_text().split(), ["HELD"])
        self.assertEqual(subprocess.run(["flock", "-n", str(self.tmp / "lock"), "true"]).returncode, 0)

    def test_no_arguments_is_a_usage_error(self):
        self.assertNotEqual(self.run_wrapper().returncode, 0)


class SharedLock(unittest.TestCase):
    """foodsy_cron.sh and foodsy_agent_prune.sh give way to a release (same lock file as pull_release.sh)."""

    def test_cron_and_prune_do_nothing_while_the_lock_is_held(self):
        tmp = pathlib.Path(tempfile.mkdtemp())
        self.addCleanup(shutil.rmtree, tmp, True)
        bin_dir = tmp / "bin"
        bin_dir.mkdir()
        log = tmp / "docker.log"
        fake = bin_dir / "docker"
        fake.write_text('#!/bin/sh\necho "$*" >> "%s"\n' % log)
        fake.chmod(0o755)
        root = tmp / "foodsy"
        root.mkdir()
        (root / "docker-compose.prod.yml").write_text("")
        env = {"PATH": f"{bin_dir}:{os.environ['PATH']}", "FOODSY_ROOT": str(root), "FOODSY_LOCK_FILE": str(tmp / "lock")}
        with hold_lock(tmp / "lock"):
            for name in ("foodsy_cron.sh", "foodsy_agent_prune.sh"):
                r = subprocess.run(["bash", str(SCRIPTS / name)], env=env, capture_output=True, text=True)
                self.assertEqual(r.returncode, 0, f"{name}: {r.stderr}")
                self.assertIn("release is in progress", r.stdout, name)
        self.assertFalse(log.exists())

    def test_cron_and_prune_hold_the_lock_for_the_whole_artisan_run(self):
        tmp = pathlib.Path(tempfile.mkdtemp())
        self.addCleanup(shutil.rmtree, tmp, True)
        (tmp / "bin").mkdir()
        probe = tmp / "probe.txt"
        fake = tmp / "bin" / "docker"
        fake.write_text('#!/bin/sh\nflock -n "%s" true && echo FREE >> "%s" || echo HELD >> "%s"\n' % (tmp / "lock", probe, probe))
        fake.chmod(0o755)
        root = tmp / "foodsy"
        root.mkdir()
        (root / "docker-compose.prod.yml").write_text("")
        env = {"PATH": f"{tmp / 'bin'}:{os.environ['PATH']}", "FOODSY_ROOT": str(root), "FOODSY_LOCK_FILE": str(tmp / "lock")}
        for name in ("foodsy_cron.sh", "foodsy_agent_prune.sh"):
            r = subprocess.run(["bash", str(SCRIPTS / name)], env=env, capture_output=True, text=True)
            self.assertEqual(r.returncode, 0, r.stderr)
        self.assertEqual(probe.read_text().split(), ["HELD", "HELD"])

    def test_every_script_that_changes_containers_uses_the_same_default_lock(self):
        for name in ("pull_release.sh", "foodsy_cron.sh", "foodsy_agent_prune.sh", "foodsy_compose.sh", "lib_foodsy.sh"):
            self.assertIn("/run/foodsy-release.lock", (SCRIPTS / name).read_text(), name)

    def test_no_script_outside_the_release_removes_or_recreates_containers(self):
        for path in SCRIPTS.glob("*.sh"):
            text = path.read_text()
            if path.name in ("pull_release.sh", "foodsy_compose.sh"):
                continue
            for pattern in (r"compose[^\n]* down", r"compose[^\n]* up\b", r"compose[^\n]* rm\b", r"docker rm\b", r"--force-recreate"):
                code = "\n".join(line for line in text.splitlines() if not line.lstrip().startswith("#"))
                self.assertIsNone(re.search(pattern, code), f"{path.name}: {pattern}")


if __name__ == "__main__":
    unittest.main()
