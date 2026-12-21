"""Tests of pull_release.sh with a fake `docker` on PATH: no Docker, no network, no VM.

The fake records every call. Its behaviour comes from the environment:
  FAKE_UP_FAIL_CALLS     space-separated numbers: the `compose ... up` calls that fail like an unhealthy release (1 = the first one)
  FAKE_UP_REMOVAL_CALLS  the `up` calls that fail with Docker's "removal of container ... is already in progress"
  FAKE_UP_SLEEP          seconds every `up` takes (to overlap two runs)
  FAKE_UP_CRASH          the `up` call that kills the script (SIGTERM), as an unexpected error would
  FAKE_PULL_FAIL         `docker pull` fails
  FAKE_REMOVING_POLLS    the first N state queries of the app container say "removing"
  FAKE_IMAGE_MISMATCH    the app container reports another image than deploy.env
  FAKE_LOCK_PROBE        path of the lock file: every `up` records whether it was HELD or FREE at that moment
Files in FAKE_STATE: status (running|dead|...), health (healthy|unhealthy), no_app (no container at all).
"""

from __future__ import annotations

import contextlib
import fcntl
import json
import os
import pathlib
import shutil
import subprocess
import tempfile
import time
import unittest

HERE = pathlib.Path(__file__).resolve().parent
SCRIPTS = HERE.parent
PULL = SCRIPTS / "pull_release.sh"
MANIFEST = SCRIPTS / "release_manifest.py"

OLD = "ghcr.io/182marco/foodsy@sha256:" + "1" * 64
NEW = "ghcr.io/182marco/foodsy@sha256:" + "2" * 64
COMMIT_NEW = "c" * 40
COMMIT_OLD = "d" * 40

FAKE_DOCKER = """#!/usr/bin/env bash
echo "$*" >> "$FAKE_LOG"
case "$1" in
  pull) [ -n "$FAKE_PULL_FAIL" ] && { echo "Error: pull access denied" >&2; exit 1; }; exit 0 ;;
  create) echo fake-container ;;
  cp)
    src="${2#*:}"
    cp -R "$FAKE_BUNDLE/." "$3/"
    ;;
  rm)
    # a plain `rm <id>` of a dead container revives the fake (the container is gone, the next one runs)
    [ "$2" = app1 ] && [ "$(cat "$FAKE_STATE/status" 2>/dev/null)" = dead ] && echo running > "$FAKE_STATE/status"
    exit 0
    ;;
  ps) [ -f "$FAKE_STATE/no_app" ] || echo app1 ;;
  inspect)
    case " $* " in
      *State.Health*) cat "$FAKE_STATE/health" 2>/dev/null || echo healthy ;;
      *State.Status*)
        n=$(cat "$FAKE_STATE/removing_polls" 2>/dev/null || echo 0)
        if [ "$n" -lt "${FAKE_REMOVING_POLLS:-0}" ]; then
          echo $((n + 1)) > "$FAKE_STATE/removing_polls"
          echo removing
        else
          cat "$FAKE_STATE/status" 2>/dev/null || echo running
        fi
        ;;
      *Config.Image*) [ -n "$FAKE_IMAGE_MISMATCH" ] && echo "other/image@sha256:0" || grep -E '^APP_IMAGE=' "$FOODSY_STATE_DIR/deploy.env" | cut -d= -f2- ;;
      *Labels*) echo app ;;
    esac
    ;;
  compose)
    case " $* " in
      *" up "*)
        n=$(cat "$FAKE_STATE/up_calls" 2>/dev/null || echo 0)
        n=$((n + 1))
        echo "$n" > "$FAKE_STATE/up_calls"
        grep -E '^APP_IMAGE=' "$FOODSY_STATE_DIR/deploy.env" | cut -d= -f2- >> "$FAKE_STATE/up_images"
        [ -n "$FAKE_LOCK_PROBE" ] && python3 -c "import fcntl,sys; f=open(sys.argv[1],'w')
try:
    fcntl.flock(f, fcntl.LOCK_EX|fcntl.LOCK_NB); print('FREE')
except OSError:
    print('HELD')" "$FAKE_LOCK_PROBE" >> "$FAKE_STATE/lock_probe"
        [ -n "$FAKE_UP_SLEEP" ] && sleep "$FAKE_UP_SLEEP"
        [ "$FAKE_UP_CRASH" = "$n" ] && kill -TERM $PPID && sleep 1
        for bad in $FAKE_UP_REMOVAL_CALLS; do
          if [ "$bad" = "$n" ]; then
            echo "Error response from daemon: removal of container foodsy-app-1 is already in progress" >&2
            exit 1
          fi
        done
        for bad in $FAKE_UP_FAIL_CALLS; do
          [ "$bad" = "$n" ] && exit 1
        done
        ;;
    esac
    exit 0
    ;;
  *) exit 0 ;;
esac
"""


class PullReleaseTest(unittest.TestCase):
    def setUp(self):
        self.tmp = pathlib.Path(tempfile.mkdtemp())
        self.state = self.tmp / "state"
        self.state.mkdir()
        self.bin = self.tmp / "bin"
        self.bin.mkdir()
        self.bundle = self.tmp / "bundle"
        self.bundle.mkdir()
        self.log = self.tmp / "docker.log"
        self.log.write_text("")
        self.fake_state = self.tmp / "fake_state"
        self.fake_state.mkdir()
        (self.bin / "docker").write_text(FAKE_DOCKER)
        (self.bin / "docker").chmod(0o755)
        shutil.copy(MANIFEST, self.bundle / "release_manifest.py")
        # the validator installed by hand on the VM (never taken from the release)
        shutil.copy(MANIFEST, self.state / "release_manifest.py")
        (self.bundle / "docker-compose.prod.yml").write_text("# new compose\n")
        self.write_release(NEW, COMMIT_NEW)
        (self.state / "docker-compose.prod.yml").write_text("# old compose\n")
        self.write_env(OLD, COMMIT_OLD)

    def tearDown(self):
        shutil.rmtree(self.tmp, ignore_errors=True)

    def write_release(self, app, commit):
        manifest = {"schema": "foodsy-release/1", "commit": commit, "app": app}
        (self.bundle / "release.json").write_text(json.dumps(manifest))

    def write_env(self, app, commit, extra=""):
        (self.state / "deploy.env").write_text(f"APP_IMAGE={app}\nCOMMIT={commit}\n{extra}")

    def run_pull(self, fail_calls="", **extra):
        return self.popen_pull(fail_calls, **extra).communicate_result()

    def popen_pull(self, fail_calls="", **extra):
        env = {
            "PATH": f"{self.bin}:{os.environ['PATH']}",
            "FAKE_LOG": str(self.log),
            "FAKE_BUNDLE": str(self.bundle),
            "FAKE_STATE": str(self.fake_state),
            "FAKE_UP_FAIL_CALLS": fail_calls,
            "FOODSY_STATE_DIR": str(self.state),
            "FOODSY_LOCK_FILE": str(self.tmp / "lock"),
            "FOODSY_WAIT_TIMEOUT": "5",
            "FOODSY_POLL": "0",
            "FOODSY_RETRY_PAUSE": "0",
            "FOODSY_REMOVAL_WAIT": "5",
        }
        env.update(extra)
        proc = subprocess.Popen(["bash", str(PULL)], env=env, stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True)

        def communicate_result():
            out, err = proc.communicate(timeout=60)
            return subprocess.CompletedProcess(proc.args, proc.returncode, out, err)

        proc.communicate_result = communicate_result
        return proc

    def up_calls(self):
        return [line for line in self.log.read_text().splitlines() if " up " in f" {line} "]

    def env_value(self, key):
        for line in (self.state / "deploy.env").read_text().splitlines():
            if line.startswith(key + "="):
                return line.split("=", 1)[1]
        return None

    def test_release_cannot_replace_the_installed_validator(self):
        (self.bundle / "release_manifest.py").write_text("# a release trying to approve itself\n")
        before = (self.state / "release_manifest.py").read_bytes()
        result = self.run_pull()
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual((self.state / "release_manifest.py").read_bytes(), before)

    def test_missing_installed_validator_deploys_nothing(self):
        (self.state / "release_manifest.py").unlink()
        result = self.run_pull()
        self.assertNotEqual(result.returncode, 0)
        self.assertEqual(self.env_value("APP_IMAGE"), OLD)
        self.assertEqual(self.up_calls(), [])

    def test_previous_directory_is_private(self):
        result = self.run_pull()
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual((self.state / "previous").stat().st_mode & 0o777, 0o700)

    def test_new_release_is_deployed(self):
        result = self.run_pull()
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(self.env_value("APP_IMAGE"), NEW)
        self.assertEqual(self.env_value("COMMIT"), COMMIT_NEW)
        self.assertEqual(len(self.up_calls()), 1)
        self.assertEqual((self.state / "docker-compose.prod.yml").read_text(), "# new compose\n")
        self.assertEqual((self.state / "previous" / "deploy.env").read_text(), f"APP_IMAGE={OLD}\nCOMMIT={COMMIT_OLD}\n")
        self.assertTrue((self.state / "release_manifest.py").exists())

    def test_same_digest_does_nothing(self):
        self.write_release(OLD, COMMIT_OLD)
        result = self.run_pull()
        self.assertEqual(result.returncode, 0)
        self.assertIn("nothing to do", result.stdout)
        self.assertEqual(self.up_calls(), [])

    def test_failed_health_check_goes_back_to_previous(self):
        result = self.run_pull(fail_calls="1")
        self.assertEqual(result.returncode, 1, result.stdout + result.stderr)
        self.assertEqual(self.env_value("APP_IMAGE"), OLD)
        self.assertEqual(self.env_value("FAILED_APP"), NEW)
        self.assertEqual((self.state / "docker-compose.prod.yml").read_text(), "# old compose\n")
        self.assertEqual(len(self.up_calls()), 2)

    def test_failed_release_is_not_retried(self):
        self.run_pull(fail_calls="1")
        calls_after_first = len(self.up_calls())
        result = self.run_pull()
        self.assertEqual(result.returncode, 0)
        self.assertIn("not retried", result.stdout)
        self.assertEqual(len(self.up_calls()), calls_after_first)

    def test_both_releases_unhealthy_exits_loudly(self):
        result = self.run_pull(fail_calls="1 2")
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("intervene by hand", result.stderr)
        self.assertEqual(self.env_value("APP_IMAGE"), OLD)

    def test_invalid_manifest_changes_nothing(self):
        (self.bundle / "release.json").write_text(json.dumps({"schema": "x"}))
        result = self.run_pull()
        self.assertNotEqual(result.returncode, 0)
        self.assertEqual(self.env_value("APP_IMAGE"), OLD)
        self.assertEqual(self.up_calls(), [])

    def test_first_deploy_with_empty_env_succeeds(self):
        (self.state / "deploy.env").write_text("")
        (self.state / "docker-compose.prod.yml").unlink()
        result = self.run_pull()
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(self.env_value("APP_IMAGE"), NEW)
        self.assertEqual(len(self.up_calls()), 1)
        self.assertFalse((self.state / "previous" / "docker-compose.prod.yml").exists())

    def test_first_deploy_failure_has_no_rollback_and_is_not_retried(self):
        (self.state / "deploy.env").write_text("")
        (self.state / "docker-compose.prod.yml").unlink()
        result = self.run_pull(fail_calls="1")
        self.assertEqual(result.returncode, 1)
        self.assertIn("first release", result.stderr)
        self.assertEqual(self.env_value("FAILED_APP"), NEW)
        self.assertEqual(len(self.up_calls()), 1)
        again = self.run_pull()
        self.assertEqual(again.returncode, 0)
        self.assertEqual(len(self.up_calls()), 1)

    def test_release_container_is_created_with_a_command(self):
        # FROM scratch images have no command: `docker create IMAGE` alone fails on a real Docker
        self.run_pull()
        creates = [line for line in self.log.read_text().splitlines() if line.startswith("create ")]
        self.assertEqual(len(creates), 1)
        self.assertEqual(len(creates[0].split()), 3, creates[0])

    def test_no_destructive_docker_command_is_ever_issued(self):
        self.run_pull(fail_calls="1")
        text = self.log.read_text()
        for forbidden in (" down", "-v", "volume", "migrate", "seed", "system prune", "rm -f"):
            self.assertNotIn(forbidden, text)

    # --- robustness (incident of 2026-12-19) ---------------------------------------------------------------------

    def test_removal_in_progress_is_waited_for_and_up_is_retried(self):
        result = self.run_pull(FAKE_UP_REMOVAL_CALLS="1")
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(len(self.up_calls()), 2)
        self.assertEqual(self.env_value("APP_IMAGE"), NEW)
        self.assertIn("still removing", result.stdout)
        self.assertEqual(self.status("result"), "deployed")

    def test_removal_in_progress_during_the_rollback_does_not_defeat_it(self):
        # the exact sequence of the incident: the new release fails, the rollback meets "removal ... already in progress"
        result = self.run_pull(fail_calls="1", FAKE_UP_REMOVAL_CALLS="2")
        self.assertEqual(result.returncode, 1, result.stdout + result.stderr)
        self.assertEqual(len(self.up_calls()), 3)
        self.assertEqual(self.env_value("APP_IMAGE"), OLD)
        self.assertEqual(self.env_value("FAILED_APP"), NEW)
        self.assertIn("back on", result.stdout)
        self.assertEqual(self.status("result"), "rolled-back")

    def test_removal_that_never_ends_gives_up_after_the_attempts(self):
        result = self.run_pull(FAKE_UP_REMOVAL_CALLS="1 2 3 4 5 6")
        self.assertNotEqual(result.returncode, 0)
        self.assertEqual(len(self.up_calls()), 3 + 3)  # 3 for the new release, 3 for the rollback: bounded, never a loop
        self.assertIn("intervene by hand", result.stderr)
        self.assertIn("diagnostics", result.stdout)

    def test_a_container_being_removed_is_waited_for_before_up(self):
        result = self.run_pull(FAKE_REMOVING_POLLS="3")
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertIn("being removed: waiting", result.stdout)
        self.assertEqual(len(self.up_calls()), 1)

    def test_a_dead_app_container_is_removed_without_force(self):
        (self.fake_state / "status").write_text("dead")
        result = self.run_pull()
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        calls = self.log.read_text().splitlines()
        self.assertTrue(any(line.startswith("rm app1") for line in calls), calls)
        self.assertEqual(len(self.up_calls()), 1)

    def test_pull_error_changes_nothing_and_says_why(self):
        result = self.run_pull(FAKE_PULL_FAIL="1")
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("could not pull", result.stderr)
        self.assertEqual(self.env_value("APP_IMAGE"), OLD)
        self.assertEqual(self.up_calls(), [])
        self.assertEqual(self.status("result"), "fetch-failed")
        # the next run, with the registry back, deploys normally: a transient error is not remembered
        again = self.run_pull()
        self.assertEqual(again.returncode, 0, again.stdout + again.stderr)
        self.assertEqual(self.env_value("APP_IMAGE"), NEW)

    def test_two_deploys_at_the_same_time_run_one_up(self):
        first = self.popen_pull(FAKE_UP_SLEEP="2")
        time.sleep(0.7)
        second = self.popen_pull(FAKE_UP_SLEEP="2")
        r2 = second.communicate_result()
        r1 = first.communicate_result()
        self.assertEqual(r1.returncode, 0, r1.stdout + r1.stderr)
        self.assertEqual(r2.returncode, 0, r2.stdout + r2.stderr)
        self.assertIn("in progress", r2.stdout)
        self.assertEqual(len(self.up_calls()), 1)

    def test_the_lock_is_shared_with_the_other_scripts(self):
        with hold_lock(self.tmp / "lock"):
            result = self.run_pull()
        self.assertEqual(result.returncode, 0)
        self.assertIn("in progress", result.stdout)
        self.assertEqual(self.log.read_text(), "")  # not even a pull

    def test_maintenance_file_pauses_without_touching_anything(self):
        (self.state / "MAINTENANCE").write_text("")
        result = self.run_pull()
        self.assertEqual(result.returncode, 0)
        self.assertIn("paused", result.stdout)
        self.assertEqual(self.log.read_text(), "")
        self.assertEqual(self.env_value("APP_IMAGE"), OLD)
        (self.state / "MAINTENANCE").unlink()
        self.assertEqual(self.run_pull().returncode, 0)
        self.assertEqual(self.env_value("APP_IMAGE"), NEW)

    def test_same_digest_but_unhealthy_app_is_brought_up_again(self):
        self.write_release(OLD, COMMIT_OLD)
        (self.fake_state / "health").write_text("unhealthy")
        result = self.run_pull()
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(len(self.up_calls()), 1)
        self.assertEqual(self.env_value("APP_IMAGE"), OLD)
        self.assertEqual(self.status("result"), "healed")

    def test_same_digest_with_no_container_is_brought_up_again(self):
        self.write_release(OLD, COMMIT_OLD)
        (self.fake_state / "no_app").write_text("")
        result = self.run_pull()
        self.assertEqual(len(self.up_calls()), 1, result.stdout + result.stderr)

    def test_failed_release_is_not_retried_but_a_broken_app_is_healed(self):
        # both releases unhealthy: the previous one is restored in deploy.env but the app is down
        self.run_pull(fail_calls="1 2")
        calls = len(self.up_calls())
        (self.fake_state / "health").write_text("unhealthy")
        result = self.run_pull()
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertIn("not retried", result.stdout)
        self.assertEqual(len(self.up_calls()), calls + 1)
        self.assertEqual(self.env_value("APP_IMAGE"), OLD)

    def test_starting_app_is_left_alone(self):
        self.write_release(OLD, COMMIT_OLD)
        (self.fake_state / "health").write_text("starting")
        self.run_pull()
        self.assertEqual(self.up_calls(), [])

    def test_unexpected_death_after_the_files_changed_restores_them(self):
        result = self.run_pull(FAKE_UP_CRASH="1")
        self.assertNotEqual(result.returncode, 0)
        self.assertEqual(self.env_value("APP_IMAGE"), OLD)
        self.assertEqual(self.env_value("COMMIT"), COMMIT_OLD)
        self.assertEqual((self.state / "docker-compose.prod.yml").read_text(), "# old compose\n")
        self.assertEqual(self.status("result"), "error")
        self.assertIsNone(self.env_value("FAILED_APP"))  # not a verdict on the release: the next run tries again
        self.assertEqual(self.run_pull().returncode, 0)
        self.assertEqual(self.env_value("APP_IMAGE"), NEW)

    def test_no_database_container_is_ever_removed_or_forced(self):
        self.run_pull(FAKE_UP_REMOVAL_CALLS="1", FAKE_REMOVING_POLLS="2")
        text = self.log.read_text()
        for forbidden in (" down", " -v", "--volumes", "--remove-orphans", "rm -f", "--force-recreate", "prune"):
            self.assertNotIn(forbidden, text)

    def up_images(self):
        path = self.fake_state / "up_images"
        return path.read_text().split() if path.exists() else []

    def test_rollback_starts_exactly_the_previous_image_and_nothing_else(self):
        self.run_pull(fail_calls="1")
        self.assertEqual(self.up_images(), [NEW, OLD])

    def test_rollback_after_a_removal_race_still_uses_the_previous_image(self):
        self.run_pull(fail_calls="1", FAKE_UP_REMOVAL_CALLS="2")
        self.assertEqual(self.up_images(), [NEW, OLD, OLD])

    def test_deploy_env_and_compose_always_move_together(self):
        for fail in ("", "1", "1 2"):
            self.tearDown()
            self.setUp()
            self.run_pull(fail_calls=fail)
            env_app = self.env_value("APP_IMAGE")
            compose = (self.state / "docker-compose.prod.yml").read_text()
            self.assertIn((env_app, compose), [(NEW, "# new compose\n"), (OLD, "# old compose\n")], fail)

    def test_the_lock_is_held_during_every_docker_up(self):
        self.run_pull(fail_calls="1", FAKE_LOCK_PROBE=str(self.tmp / "lock"))
        probes = (self.fake_state / "lock_probe").read_text().split()
        self.assertEqual(probes, ["HELD", "HELD"])
        probe = subprocess.run(["flock", "-n", str(self.tmp / "lock"), "true"])
        self.assertEqual(probe.returncode, 0, "the lock must be released when the script ends")

    def test_failure_to_write_deploy_env_puts_the_previous_files_back(self):
        # a full disk: the temporary file of set_var cannot be created, after the new compose file was already installed
        fake = self.bin / "mktemp"
        fake.write_text('#!/bin/sh\ncase "$*" in *.deploy.env.*) echo "mktemp: No space left on device" >&2; exit 1;; esac\nexec /usr/bin/mktemp "$@"\n')
        fake.chmod(0o755)
        result = self.run_pull()
        self.assertNotEqual(result.returncode, 0)
        self.assertEqual(self.env_value("APP_IMAGE"), OLD)
        self.assertEqual((self.state / "docker-compose.prod.yml").read_text(), "# old compose\n")
        self.assertEqual(self.up_calls(), [])

    def test_container_on_another_image_than_declared_is_brought_back(self):
        # a deploy killed half-way: files restored to OLD but a container of the other image is running
        self.write_release(OLD, COMMIT_OLD)
        result = self.run_pull(FAKE_IMAGE_MISMATCH="1")
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertEqual(len(self.up_calls()), 1)
        self.assertEqual(self.up_images(), [OLD])

    def test_first_deploy_killed_half_way_keeps_a_coherent_env(self):
        (self.state / "deploy.env").write_text("")
        (self.state / "docker-compose.prod.yml").unlink()
        result = self.run_pull(FAKE_UP_CRASH="1")
        self.assertNotEqual(result.returncode, 0)
        self.assertEqual(self.env_value("APP_IMAGE"), None)
        self.assertEqual(self.run_pull().returncode, 0)
        self.assertEqual(self.env_value("APP_IMAGE"), NEW)

    def status(self, key):
        path = self.state / "last_release.status"
        for line in path.read_text().splitlines():
            if line.startswith(key + "="):
                return line.split("=", 1)[1]
        return None


@contextlib.contextmanager
def hold_lock(path):
    """Holds the shared release lock the way another script would (flock on an open file)."""
    handle = open(path, "w")
    fcntl.flock(handle, fcntl.LOCK_EX | fcntl.LOCK_NB)
    try:
        yield
    finally:
        fcntl.flock(handle, fcntl.LOCK_UN)
        handle.close()


if __name__ == "__main__":
    unittest.main()
