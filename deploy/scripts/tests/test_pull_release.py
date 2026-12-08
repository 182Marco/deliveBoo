"""Tests of pull_release.sh with a fake `docker` on PATH: no Docker, no network, no VM.

The fake records every call. Its behaviour comes from the environment:
  FAKE_UP_FAIL_CALLS  space-separated numbers: the `compose ... up` calls that fail (1 = the first one)
"""

from __future__ import annotations

import json
import os
import pathlib
import shutil
import subprocess
import tempfile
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
  pull) exit 0 ;;
  create) echo fake-container ;;
  cp)
    src="${2#*:}"
    cp -R "$FAKE_BUNDLE/." "$3/"
    ;;
  rm) exit 0 ;;
  compose)
    case " $* " in
      *" up "*)
        n=$(cat "$FAKE_STATE/up_calls" 2>/dev/null || echo 0)
        n=$((n + 1))
        echo "$n" > "$FAKE_STATE/up_calls"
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

    def run_pull(self, fail_calls=""):
        env = {
            "PATH": f"{self.bin}:{os.environ['PATH']}",
            "FAKE_LOG": str(self.log),
            "FAKE_BUNDLE": str(self.bundle),
            "FAKE_STATE": str(self.fake_state),
            "FAKE_UP_FAIL_CALLS": fail_calls,
            "FOODSY_STATE_DIR": str(self.state),
            "FOODSY_LOCK_FILE": str(self.tmp / "lock"),
            "FOODSY_WAIT_TIMEOUT": "5",
        }
        return subprocess.run(["bash", str(PULL)], env=env, capture_output=True, text=True)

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


if __name__ == "__main__":
    unittest.main()
