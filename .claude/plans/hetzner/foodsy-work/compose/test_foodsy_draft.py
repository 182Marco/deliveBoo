"""Offline checks of the Foodsy production draft: compose, preflight, prepare_dirs, systemd cron. Nothing is started.

Run from this folder: python3 -m pytest test_foodsy_draft.py -q
"""

from __future__ import annotations

import os
import re
import shutil
import subprocess
from pathlib import Path

import pytest
import yaml

HERE = Path(__file__).resolve().parent
COMPOSE = HERE / "docker-compose.prod.draft.yml"
PREFLIGHT = HERE / "preflight.sh"
PREPARE = HERE / "prepare_dirs.sh"
TIMER = HERE / "systemd" / "foodsy-cron.timer"
SERVICE = HERE / "systemd" / "foodsy-cron.service"
DIGEST = "ghcr.io/example/foodsy@sha256:" + "a" * 64
DOCKER = shutil.which("docker")


def _load() -> dict:
    return yaml.safe_load(COMPOSE.read_text(encoding="utf-8"))


def _services() -> dict:
    return _load()["services"]


@pytest.fixture
def good_env(tmp_path: Path) -> dict:
    """A complete, FAKE environment for the preflight: no real value, all paths inside tmp_path."""
    data = tmp_path / "data"
    data.mkdir()
    env_file = tmp_path / ".env"
    env_file.write_text("APP_ENV=production\n", encoding="utf-8")
    env_file.chmod(0o600)
    return {
        "PATH": os.environ["PATH"],
        "FOODSY_IMAGE": DIGEST,
        "MYSQL_ROOT_PASSWORD": "fake-root-password-0001",
        "MYSQL_PASSWORD": "fake-app-password-0002",
        "FOODSY_DATA_DIR": str(data),
        "FOODSY_ENV_FILE": str(env_file),
    }


def _preflight(env: dict) -> subprocess.CompletedProcess:
    return subprocess.run(["bash", str(PREFLIGHT)], env=env, capture_output=True, text=True, timeout=30)


# ---------- preflight ----------

def test_a_complete_environment_passes(good_env):
    result = _preflight(good_env)
    assert result.returncode == 0, result.stderr
    assert "preflight ok" in result.stdout


@pytest.mark.parametrize(
    "image",
    [
        "ghcr.io/example/foodsy:latest",
        "ghcr.io/example/foodsy",
        "ghcr.io/example/foodsy@sha256:abc",
        "ghcr.io/example/foodsy@sha256:" + "G" * 64,
        "docker.io/example/foodsy@sha256:" + "a" * 64,
        "",
    ],
)
def test_an_image_that_is_not_pinned_by_digest_is_refused(good_env, image):
    result = _preflight({**good_env, "FOODSY_IMAGE": image})
    assert result.returncode == 1
    assert "FOODSY_IMAGE" in result.stderr


@pytest.mark.parametrize("var", ["MYSQL_ROOT_PASSWORD", "MYSQL_PASSWORD"])
def test_a_missing_or_short_database_password_is_refused_without_printing_it(good_env, var):
    value = "tiny-SECRET-9"
    for result in (_preflight({**good_env, var: ""}), _preflight({**good_env, var: value})):
        assert result.returncode == 1
        assert var in result.stderr
        assert value not in result.stdout + result.stderr


def test_root_and_application_passwords_must_differ(good_env):
    result = _preflight({**good_env, "MYSQL_PASSWORD": good_env["MYSQL_ROOT_PASSWORD"]})
    assert result.returncode == 1
    assert "must differ" in result.stderr


def test_an_env_file_readable_by_others_is_refused(good_env):
    Path(good_env["FOODSY_ENV_FILE"]).chmod(0o644)
    result = _preflight(good_env)
    assert result.returncode == 1
    assert "readable by group or others" in result.stderr


def test_a_missing_data_directory_is_refused_so_compose_never_creates_the_volume(good_env, tmp_path):
    result = _preflight({**good_env, "FOODSY_DATA_DIR": str(tmp_path / "not-mounted")})
    assert result.returncode == 1
    assert "mount the Volume first" in result.stderr
    assert not (tmp_path / "not-mounted").exists()


def test_storage_owned_by_the_wrong_uid_is_refused(good_env):
    storage = Path(good_env["FOODSY_DATA_DIR"]) / "storage"
    storage.mkdir()
    owner = os.stat(storage).st_uid
    if owner == 33:  # cannot be the case on a developer machine, but keep the test honest
        pytest.skip("storage already owned by uid 33")
    result = _preflight(good_env)
    assert result.returncode == 1
    assert "expected 33" in result.stderr


def test_the_preflight_no_longer_knows_a_public_port_setting():
    text = PREFLIGHT.read_text(encoding="utf-8")
    assert "FOODSY_HTTP_BIND" not in text


# ---------- prepare_dirs ----------

def _prepare(tmp_path: Path, *args, mounted: bool = True, extra: dict | None = None):
    data = tmp_path / "volume" / "foodsy"
    bin_dir = tmp_path / "stubs"
    bin_dir.mkdir(exist_ok=True)
    mount_stub = bin_dir / "mountpoint"
    mount_stub.write_text("#!/usr/bin/env bash\nexit %d\n" % (0 if mounted else 1), encoding="utf-8")
    mount_stub.chmod(0o755)
    chown_log = tmp_path / "chown.log"
    chown_stub = bin_dir / "chown"
    chown_stub.write_text(f'#!/usr/bin/env bash\necho "chown $*" >> "{chown_log}"\nexit 0\n', encoding="utf-8")
    chown_stub.chmod(0o755)
    env = {
        "PATH": f"{bin_dir}{os.pathsep}{os.environ['PATH']}",
        "FOODSY_DATA_DIR": str(data),
        "FOODSY_DATA_MOUNT": str(tmp_path / "volume"),
        "MOUNTPOINT_CMD": str(mount_stub),
        "CHOWN_CMD": str(chown_stub),
        **(extra or {}),
    }
    result = subprocess.run(["bash", str(PREPARE), *args], env=env, capture_output=True, text=True, timeout=30)
    return result, data, chown_log


def test_dry_run_changes_nothing(tmp_path):
    result, data, chown_log = _prepare(tmp_path)

    assert result.returncode == 0, result.stderr
    assert "would create" in result.stdout
    assert not data.exists()
    assert not chown_log.exists()


def test_apply_creates_the_three_directories_and_owns_only_storage(tmp_path):
    result, data, chown_log = _prepare(tmp_path, "--apply")

    assert result.returncode == 0, result.stderr
    assert {p.name for p in data.iterdir()} == {"mysql", "storage", "backups"}
    assert chown_log.read_text(encoding="utf-8").splitlines() == [f"chown 33:33 {data / 'storage'}"]


def test_apply_never_touches_existing_content(tmp_path):
    result, data, _ = _prepare(tmp_path, "--apply")
    assert result.returncode == 0
    (data / "storage" / "upload.jpg").write_text("keep me", encoding="utf-8")

    again, _, _ = _prepare(tmp_path, "--apply")

    assert again.returncode == 0
    assert (data / "storage" / "upload.jpg").read_text(encoding="utf-8") == "keep me"
    assert "exists:  " in again.stdout


def test_an_unmounted_volume_is_refused_and_nothing_is_created(tmp_path):
    result, data, _ = _prepare(tmp_path, "--apply", mounted=False)

    assert result.returncode == 1
    assert "not a mount point" in result.stderr
    assert not data.exists()


def test_unknown_arguments_print_usage(tmp_path):
    result, _, _ = _prepare(tmp_path, "--force")
    assert result.returncode == 2


# ---------- compose ----------

def test_no_service_publishes_a_port():
    for name, service in _services().items():
        assert not service.get("ports"), f"{name} publishes a port: the edge proxy reaches the app instead"


def test_the_app_is_reachable_only_through_the_edge_network_alias():
    app = _services()["app"]
    assert app["networks"]["edge"]["aliases"] == ["foodsy-app"]
    assert "edge" not in _services()["db"]["networks"]
    assert _load()["networks"]["edge"] == {"external": True, "name": "edge"}


def test_mysql_is_on_the_private_network_only():
    assert _services()["db"]["networks"] == ["foodsy_net"]


def test_data_are_bind_mounts_under_the_foodsy_root_on_the_volume_and_there_are_no_named_volumes():
    text = _load()
    assert "volumes" not in text
    db_mount = _services()["db"]["volumes"][0]
    app_mount = _services()["app"]["volumes"][0]
    assert db_mount["type"] == "bind" and db_mount["target"] == "/var/lib/mysql"
    assert app_mount["type"] == "bind" and app_mount["target"] == "/var/www/html/storage"
    assert db_mount["source"] == "${FOODSY_DATA_DIR:-/srv/data/foodsy}/mysql"
    assert app_mount["source"] == "${FOODSY_DATA_DIR:-/srv/data/foodsy}/storage"


def test_the_app_image_is_required_and_comes_only_from_the_digest_variable():
    assert _services()["app"]["image"].startswith("${FOODSY_IMAGE:?")
    assert "latest" not in COMPOSE.read_text(encoding="utf-8")


def test_the_app_waits_for_a_healthy_database_and_the_database_has_a_healthcheck():
    services = _services()
    assert services["app"]["depends_on"]["db"]["condition"] == "service_healthy"
    assert services["db"]["healthcheck"]["test"][0] == "CMD-SHELL"


def test_every_service_has_a_memory_limit_and_rotated_logs():
    for name, service in _services().items():
        assert service.get("mem_limit"), name
        assert service["logging"]["driver"] == "json-file", name
        assert service["logging"]["options"]["max-file"], name


def test_the_limits_fit_the_budget_of_the_shared_vm():
    def mib(value: str) -> int:
        return int(value[:-1]) * (1024 if value.endswith("g") else 1)

    total = sum(mib(s["mem_limit"]) for s in _services().values())
    assert total <= 2048, f"Foodsy limits add up to {total} MiB"


def test_no_scheduler_or_cron_service_and_no_schedule_command():
    assert not [n for n in _services() if "cron" in n or "schedul" in n]
    commands = repr({n: s.get("command", "") for n, s in _services().items()})
    assert "schedule:run" not in commands and "foodsy:cron" not in commands


@pytest.mark.skipif(DOCKER is None, reason="docker CLI not available")
def test_compose_renders_with_a_complete_fake_environment(good_env):
    result = subprocess.run(["docker", "compose", "-f", str(COMPOSE), "config", "-q"],
                            env=good_env, capture_output=True, text=True, timeout=60)
    assert result.returncode == 0, result.stderr


@pytest.mark.skipif(DOCKER is None, reason="docker CLI not available")
def test_compose_refuses_to_render_without_the_image(good_env):
    env = {k: v for k, v in good_env.items() if k != "FOODSY_IMAGE"}
    result = subprocess.run(["docker", "compose", "-f", str(COMPOSE), "config", "-q"],
                            env=env, capture_output=True, text=True, timeout=60)
    assert result.returncode != 0
    assert "FOODSY_IMAGE" in result.stderr


# ---------- cron ----------

def test_the_timer_matches_the_laravel_schedule_in_europe_zurich():
    text = TIMER.read_text(encoding="utf-8")
    assert "OnCalendar=*-*-* 04:23:00 Europe/Zurich" in text
    assert "Persistent=false" in text
    assert "Unit=foodsy-cron.service" in text


def test_the_service_runs_the_command_in_the_existing_container_and_never_the_scheduler():
    lines = [l for l in SERVICE.read_text(encoding="utf-8").splitlines() if l.startswith("ExecStart=")]
    assert len(lines) == 1
    exec_line = lines[0]
    assert " exec -T app php artisan foodsy:cron" in exec_line
    assert "schedule:run" not in exec_line and " run " not in exec_line and "--all" not in exec_line


def test_the_service_is_a_oneshot_with_a_timeout():
    text = SERVICE.read_text(encoding="utf-8")
    assert "Type=oneshot" in text and "TimeoutStartSec=" in text


def test_every_image_is_pinned_by_digest_except_the_one_the_release_provides():
    for name, service in _services().items():
        image = service["image"]
        if name == "app":
            assert image.startswith("${FOODSY_IMAGE:?"), image
        else:
            assert "@sha256:" in image and re.search(r"@sha256:[0-9a-f]{64}$", image), f"{name}: {image}"


def test_the_foodsy_compose_project_name_differs_from_the_netflixscout_one():
    netflixscout = Path(HERE.parents[2], "NetflixScout", "docker-compose.prod.yml")
    if not netflixscout.exists():
        pytest.skip("NetflixScout repository not beside this folder")
    other = yaml.safe_load(netflixscout.read_text(encoding="utf-8"))["name"]
    assert _load()["name"] == "foodsy" and other != "foodsy" and other == "netflixscout"


def test_mysql_is_not_reachable_from_the_edge_network():
    assert "edge" not in _services()["db"].get("networks", [])


# ---------- Foodsy repository Dockerfile (uncommitted digest pins) ----------

FOODSY_REPO = Path.home() / "Desktop" / "deliveBoo"


def _base_images(text: str) -> list[str]:
    """External images only: FROM lines and COPY --from references that name an image (stage names have no ':' or '@')."""
    refs = re.findall(r"^FROM\s+(\S+)", text, flags=re.M)
    refs += [r for r in re.findall(r"COPY --from=(\S+)", text) if "@" in r or ":" in r]
    return refs


@pytest.mark.skipif(not (FOODSY_REPO / "Dockerfile").exists(), reason="Foodsy repository not present")
def test_every_base_image_of_the_foodsy_dockerfile_is_pinned_by_digest():
    text = (FOODSY_REPO / "Dockerfile").read_text(encoding="utf-8")
    refs = _base_images(text)
    assert refs, "no base image found"
    for ref in refs:
        assert re.search(r"@sha256:[0-9a-f]{64}$", ref), f"not pinned: {ref}"


@pytest.mark.skipif(DOCKER is None or not (FOODSY_REPO / "Dockerfile").exists(), reason="docker or repository missing")
def test_the_pinned_digests_are_the_ones_the_local_images_report():
    text = (FOODSY_REPO / "Dockerfile").read_text(encoding="utf-8")
    refs = _base_images(text)
    for ref in refs:
        name, digest = ref.split("@", 1)
        local = subprocess.run([DOCKER, "image", "inspect", name, "--format", "{{range .RepoDigests}}{{println .}}{{end}}"],
                               capture_output=True, text=True, timeout=30)
        if local.returncode != 0:
            pytest.skip(f"{name} not present locally")  # the test never pulls
        assert any(line.endswith(digest) for line in local.stdout.split()), f"{name} digest differs from the local one"
