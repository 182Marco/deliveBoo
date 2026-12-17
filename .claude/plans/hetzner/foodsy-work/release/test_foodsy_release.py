"""Foodsy pull-based release: manifest, pull_release.sh, deploy_remote.sh and the CI draft. Offline; Docker and curl are stubs.

Run from this folder: python3 -m pytest test_foodsy_release.py -q
"""

from __future__ import annotations

import importlib.util
import re
import json
import os
import shutil
import subprocess
import sys
from pathlib import Path

import pytest
import yaml

HERE = Path(__file__).resolve().parent
PULL = HERE / "pull_release.sh"
DEPLOY = HERE / "deploy_remote.sh"
MANIFEST = HERE / "release_manifest.py"
WORKFLOW = HERE.parent / "ci-cd-foodsy.yml"
REPO = "ghcr.io/182marco/foodsy"
COMMIT = "a" * 40
APP = f"{REPO}@sha256:" + "b" * 64
APP2 = f"{REPO}@sha256:" + "c" * 64

DOCKER_STUB = r"""#!/usr/bin/env bash
echo "$*" >> "$STUB_LOG"
case "$1" in
  pull) [[ -n "${STUB_PULL_FAIL:-}" ]] && exit 1; exit 0 ;;
  image)
    ref="${@: -1}"
    if [[ -n "${STUB_NO_DIGEST:-}" ]]; then exit 0; fi
    if [[ "$ref" == *@sha256:* ]]; then echo "$ref"; else echo "${ref%%:*}@sha256:$(printf '%064d' 7)"; fi
    exit 0 ;;
  create) echo "cid-$$"; exit 0 ;;
  cp) dest="${@: -1}"; mkdir -p "$dest"; cp -R "$STUB_BUNDLE/." "$dest/"; exit 0 ;;
  rm) exit 0 ;;
esac
exit 0
"""
CURL_STUB = """#!/usr/bin/env bash
[[ -n "${STUB_SITE_DOWN:-}" && -f "$STUB_LOG.up" ]] && exit 22
[[ -n "${STUB_SITE_BAD_APP:-}" ]] && grep -q "FOODSY_IMAGE=${STUB_SITE_BAD_APP}" "$FOODSY_ROOT/deploy.env" 2>/dev/null && exit 22
exit 0
"""
COMPOSE_STUB = """#!/usr/bin/env bash
echo "COMPOSE $*" >> "$STUB_LOG"
exit 0
"""
DEPLOY_STUB = """#!/usr/bin/env bash
echo "DEPLOY $*" >> "$STUB_LOG"
exit "${STUB_DEPLOY_RC:-0}"
"""


def _manifest_module():
    spec = importlib.util.spec_from_file_location("foodsy_release_manifest", MANIFEST)
    module = importlib.util.module_from_spec(spec)
    sys.modules[spec.name] = module
    spec.loader.exec_module(module)
    return module


@pytest.fixture
def world(tmp_path: Path):
    root = tmp_path / "foodsy"
    (root / "bin").mkdir(parents=True)
    (root / "config").mkdir()
    (root / "config" / "compose.env").write_text("MYSQL_PASSWORD=x\n", encoding="utf-8")
    shutil.copy(MANIFEST, root / "bin" / "release_manifest.py")
    bundle = tmp_path / "bundle"
    (bundle / "scripts").mkdir(parents=True)
    (bundle / "docker-compose.prod.yml").write_text("services: {}\n", encoding="utf-8")
    (bundle / "scripts" / "deploy_remote.sh").write_text(DEPLOY_STUB, encoding="utf-8")
    (bundle / "release.json").write_text(json.dumps(_manifest_module().create(COMMIT, APP, "2026-12-06T10:00:00Z")), encoding="utf-8")
    bin_dir = tmp_path / "bin"
    bin_dir.mkdir()
    for name, body in (("docker", DOCKER_STUB), ("flock", "#!/usr/bin/env bash\nexit 0\n")):
        stub = bin_dir / name
        stub.write_text(body, encoding="utf-8")
        stub.chmod(0o755)
    log = tmp_path / "calls.log"
    values = {
        "PATH": f"{bin_dir}{os.pathsep}{os.environ['PATH']}",
        "FOODSY_ROOT": str(root),
        "STUB_LOG": str(log),
        "STUB_BUNDLE": str(bundle),
        "DOMAIN": "foodsy.example.test",
    }
    return {"root": root, "bundle": bundle, "values": values, "log": log, "bin": bin_dir}


def _pull(world, **extra):
    return subprocess.run(["bash", str(PULL)], env={**world["values"], **extra}, capture_output=True, text=True, timeout=60)


def _calls(world):
    return world["log"].read_text(encoding="utf-8").splitlines() if world["log"].exists() else []


def _deploys(world):
    return [c for c in _calls(world) if c.startswith("DEPLOY ")]


def _write_manifest(world, data):
    (world["bundle"] / "release.json").write_text(json.dumps(data), encoding="utf-8")


def test_a_new_release_deploys_its_digest_and_installs_the_bundle(world):
    result = _pull(world)

    assert result.returncode == 0, result.stderr
    assert (world["root"] / "app" / "docker-compose.prod.yml").exists()
    assert _deploys(world) == [f"DEPLOY --digest {APP} sha-{'a' * 12}"]


def test_a_running_release_does_nothing(world):
    (world["root"] / "state").mkdir()
    (world["root"] / "state" / "current.env").write_text(f"TAG=x\nAPP_IMAGE={APP}\n", encoding="utf-8")

    result = _pull(world)

    assert result.returncode == 0 and "up to date" in result.stdout
    assert _deploys(world) == []


def test_a_failed_release_is_not_retried_by_every_timer_tick(world):
    assert _pull(world, STUB_DEPLOY_RC="1").returncode == 1
    assert (world["root"] / "state" / "failed.env").exists()

    second = _pull(world, STUB_DEPLOY_RC="1")

    assert second.returncode == 0 and "already failed" in second.stdout
    assert len(_deploys(world)) == 1


def test_a_manifest_of_another_project_or_with_a_tag_is_rejected(world):
    manifest = json.loads((world["bundle"] / "release.json").read_text(encoding="utf-8"))
    manifest["project"] = "netflixscout"
    _write_manifest(world, manifest)
    assert _pull(world).returncode == 1
    manifest["project"] = "foodsy"
    manifest["images"]["app"] = f"{REPO}:latest"
    _write_manifest(world, manifest)
    assert _pull(world).returncode == 1
    assert not (world["root"] / "app").exists()
    assert _deploys(world) == []


def test_a_failed_pull_changes_nothing(world):
    result = _pull(world, STUB_PULL_FAIL="1")

    assert result.returncode == 1
    assert not (world["root"] / "app").exists()
    assert _deploys(world) == []


def test_the_validator_is_the_one_on_the_vm(world):
    (world["root"] / "bin" / "release_manifest.py").unlink()

    assert _pull(world).returncode != 0


def test_the_release_container_is_removed_again_and_no_destructive_command_runs(world):
    _pull(world)
    _pull(world, STUB_DEPLOY_RC="1")

    for call in _calls(world):
        words = call.split()
        assert "down" not in words and "prune" not in words and "volume" not in words, call
        assert not (words[:1] == ["rm"] and "-v" in words), call
    assert sum(1 for c in _calls(world) if c.startswith("rm ")) == 2


def _deploy(world, *args, **extra):
    env = {**world["values"], "HEALTH_ATTEMPTS": "2", "HEALTH_SLEEP": "0", **extra}
    return subprocess.run(["bash", str(DEPLOY), *args], env=env, capture_output=True, text=True, timeout=60)


@pytest.fixture
def deploy_world(world):
    (world["root"] / "config").mkdir(exist_ok=True)
    (world["root"] / "config" / "compose.env").write_text("MYSQL_PASSWORD=x\n", encoding="utf-8")
    compose_stub = world["bin"] / "docker"
    compose_stub.write_text(DOCKER_STUB.replace('case "$1" in', 'if [[ "$1" == compose ]]; then echo "COMPOSE $*" >> "$STUB_LOG"; exit 0; fi\ncase "$1" in'), encoding="utf-8")
    compose_stub.chmod(0o755)
    curl = world["bin"] / "curl"
    curl.write_text(CURL_STUB, encoding="utf-8")
    curl.chmod(0o755)
    (world["root"] / "app").mkdir(exist_ok=True)
    (world["root"] / "app" / "docker-compose.prod.yml").write_text("services: {}\n", encoding="utf-8")
    return world


def test_deploy_writes_only_the_image_to_deploy_env_and_keeps_secrets_out(deploy_world):
    result = _deploy(deploy_world, "--digest", APP, "sha-1")

    assert result.returncode == 0, result.stderr
    text = (deploy_world["root"] / "deploy.env").read_text(encoding="utf-8")
    assert f"FOODSY_IMAGE={APP}" in text
    assert "PASSWORD" not in text


def test_compose_is_called_with_both_env_files(deploy_world):
    _deploy(deploy_world, "--digest", APP, "sha-1")

    compose = [c for c in _calls(deploy_world) if c.startswith("COMPOSE ")]
    assert compose and all("--env-file" in c and "compose.env" in c and "deploy.env" in c for c in compose), compose


def test_deploy_refuses_without_the_secrets_file(deploy_world):
    (deploy_world["root"] / "config" / "compose.env").unlink()

    result = _deploy(deploy_world, "--digest", APP, "sha-1")

    assert result.returncode == 1
    assert "database secrets" in result.stderr or "compose.env missing" in result.stderr


@pytest.mark.parametrize("ref", [f"{REPO}:latest", "docker.io/x/y@sha256:" + "a" * 64, f"{REPO}@sha256:abc"])
def test_deploy_refuses_anything_but_a_ghcr_digest(deploy_world, ref):
    result = _deploy(deploy_world, "--digest", ref, "sha-1")

    assert result.returncode == 2
    assert not any(c.startswith("COMPOSE") for c in _calls(deploy_world))


def test_a_digest_docker_does_not_report_is_refused(deploy_world):
    result = _deploy(deploy_world, "--digest", APP, "sha-1", STUB_NO_DIGEST="1")

    assert result.returncode == 1
    assert "not reported by Docker" in result.stderr
    assert not any(c.startswith("COMPOSE") for c in _calls(deploy_world))


def test_a_bad_release_rolls_back_to_the_recorded_digest_without_pulling(deploy_world):
    assert _deploy(deploy_world, "--digest", APP, "good1").returncode == 0
    before = len(_calls(deploy_world))

    result = _deploy(deploy_world, "--digest", APP2, "bad2", STUB_SITE_BAD_APP=APP2)

    assert result.returncode == 1
    assert "rolling back to good1" in result.stderr
    assert f"FOODSY_IMAGE={APP}" in (deploy_world["root"] / "deploy.env").read_text(encoding="utf-8")
    after = _calls(deploy_world)[before:]
    last_pull = max((i for i, c in enumerate(after) if c.startswith("pull")), default=-1)
    assert last_pull < max(i for i, c in enumerate(after) if c.startswith("COMPOSE"))  # rollback is after the failed up


def test_the_deploy_script_never_removes_anything(deploy_world):
    _deploy(deploy_world, "--digest", APP, "good1")
    _deploy(deploy_world, "--digest", APP2, "bad2", STUB_SITE_BAD_APP=APP2)

    for call in _calls(deploy_world):
        words = call.split()
        assert "down" not in words and "prune" not in words and "rm" not in words, call
        assert "-v" not in words and "--volumes" not in words, call


def test_the_ci_draft_has_no_ssh_and_publishes_the_manifest_after_validation():
    text = WORKFLOW.read_text(encoding="utf-8")
    for forbidden in ("ssh ", "DEPLOY_SSH_KEY", "DEPLOY_HOST"):
        assert forbidden not in text
    doc = yaml.safe_load(text)
    assert set(doc["jobs"]) == {"test", "security", "release"}
    steps = doc["jobs"]["release"]["steps"]
    validate_at = next(i for i, s in enumerate(steps) if "validate release/release.json" in s.get("run", ""))
    push_release = next(i for i, s in enumerate(steps) if "deploy/release/Dockerfile" in str(s.get("with", {})))
    assert validate_at < push_release
    assert doc["jobs"]["release"]["permissions"]["packages"] == "write"


# ---------- systemd units and isolation from NetflixScout (structure only) ----------

import configparser


def _unit(path: Path) -> configparser.ConfigParser:
    parser = configparser.ConfigParser(strict=False, interpolation=None)
    parser.optionxform = str
    parser.read_string(path.read_text(encoding="utf-8"))
    return parser


def test_foodsy_release_units_are_one_shot_and_wait_for_the_volume():
    service = _unit(HERE / "systemd" / "foodsy-release.service")
    timer = _unit(HERE / "systemd" / "foodsy-release.timer")
    assert service["Service"]["Type"] == "oneshot"
    assert service["Service"]["ExecStart"] == "/srv/foodsy/bin/pull_release.sh"
    assert service["Unit"]["RequiresMountsFor"] == "/srv/data"
    assert timer["Timer"]["Unit"] == "foodsy-release.service" and timer["Timer"]["OnUnitActiveSec"] == "5min"


def test_foodsy_and_netflixscout_use_distinct_units_roots_and_locks():
    ns = Path(HERE.parents[2], "NetflixScout")
    if not (ns / "scripts" / "pull_release.sh").exists():
        pytest.skip("NetflixScout repository not beside this folder")
    ns_pull = "\n".join(l for l in (ns / "scripts" / "pull_release.sh").read_text(encoding="utf-8").splitlines() if not l.lstrip().startswith("#"))
    foodsy_pull = "\n".join(l for l in (HERE / "pull_release.sh").read_text(encoding="utf-8").splitlines() if not l.lstrip().startswith("#"))
    assert "/srv/netflixscout" in ns_pull and "/srv/foodsy" not in ns_pull
    assert "/srv/foodsy" in foodsy_pull and "netflixscout" not in foodsy_pull.lower()
    assert "pull.lock" in ns_pull and "pull.lock" in foodsy_pull
    assert not (ns / "deploy" / "host" / "foodsy-release.timer").exists()
    ns_timer = _unit(ns / "deploy" / "host" / "netflixscout-release.timer")["Timer"]["Unit"]
    assert ns_timer != _unit(HERE / "systemd" / "foodsy-release.timer")["Timer"]["Unit"]


def test_no_deploy_script_echoes_a_secret_value():
    for path in (HERE / "deploy_remote.sh", HERE / "pull_release.sh"):
        for line in path.read_text(encoding="utf-8").splitlines():
            if line.lstrip().startswith("#"):
                continue
            assert not re.search(r"echo[^#]*\$\{?[A-Z_]*_(PASSWORD|TOKEN|SECRET|KEY)\b", line), line


def test_the_foodsy_ci_pushes_by_digest_and_builds_the_manifest_from_that_digest():
    text = WORKFLOW.read_text(encoding="utf-8")
    assert "steps.app.outputs.digest" in text
    assert "ghcr.io/182marco/foodsy@$DIGEST" in text or "--app \"ghcr.io/182marco/foodsy@$DIGEST\"" in text
    assert "ghcr.io/182marco/foodsy-release:prod" in text
    assert "deploy.yml" in text and "demo-cron.yml" in text  # the Northflank workflows are named, not replaced
