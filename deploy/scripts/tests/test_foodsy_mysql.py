"""Foodsy on MySQL 8.4 (offline): the production compose, the preflight, the data directories and the backup.

No Docker daemon is needed: the compose is rendered only when the `docker` CLI exists, and the backup runs with a fake
`docker`. No secret is used: every password is a fixed test string that must never appear in an output or a log.
"""

from __future__ import annotations

import gzip
import os
import pathlib
import re
import shutil
import stat
import subprocess
import tempfile
import unittest

import yaml

HERE = pathlib.Path(__file__).resolve().parent
REPO = HERE.parents[2]
COMPOSE = REPO / "docker-compose.prod.yml"
SCRIPTS = HERE.parent
PREFLIGHT = SCRIPTS / "preflight.sh"
PREPARE = SCRIPTS / "prepare_dirs.sh"
BACKUP = SCRIPTS / "mysql_backup.sh"

MYSQL_DIGEST = "sha256:dda33f32f0a2dce4cdbf3ffc3ea4db2a99d8f3fa4f22ad41986995f5b9fa46e5"
APP_DIGEST = "ghcr.io/182marco/foodsy@sha256:" + "a" * 64
ROOT_PW = "TEST-root-password-0123456789"
APP_PW = "TEST-app-password-0123456789ab"


def _compose() -> dict:
    return yaml.safe_load(COMPOSE.read_text(encoding="utf-8"))


class ComposeIsMysqlAndPrivate(unittest.TestCase):
    def setUp(self):
        self.text = COMPOSE.read_text(encoding="utf-8")
        self.doc = _compose()
        self.services = self.doc["services"]

    def test_no_sqlite_is_left_in_the_production_compose(self):
        self.assertNotIn("sqlite", self.text.lower())
        self.assertNotIn("database.sqlite", self.text)

    def test_the_database_is_mysql_84_pinned_by_digest(self):
        image = self.services["db"]["image"]
        self.assertEqual(image, "mysql:8.4@" + MYSQL_DIGEST)

    def test_the_application_is_required_to_come_from_a_digest_variable(self):
        self.assertIn("${APP_IMAGE:?", self.services["app"]["image"])

    def test_the_application_gets_its_database_password_from_deploy_env_only(self):
        env = self.services["app"]["environment"]
        self.assertIn("${DB_PASSWORD:?", env["DB_PASSWORD"])
        # MySQL unless deploy.env says otherwise: a release never changes the database by itself
        self.assertEqual(env["DB_CONNECTION"], "${DB_CONNECTION:-mysql}")
        self.assertEqual(env["DB_HOST"], "${DB_HOST:-db}")
        self.assertEqual(env["DB_PORT"], "${DB_PORT:-3306}")

    def test_postgresql_is_pinned_private_and_only_started_by_its_profile(self):
        pg = self.services["pg"]
        self.assertRegex(pg["image"], r"^postgres:16@sha256:[0-9a-f]{64}$")
        self.assertEqual(pg["profiles"], ["pg"])
        self.assertEqual(pg["networks"], ["foodsy_net"])
        self.assertEqual(pg["env_file"], ["/srv/foodsy/pg.env"])
        self.assertNotIn("/srv/foodsy/pg.env", self.services["app"].get("env_file", []))
        self.assertNotIn("POSTGRES_PASSWORD", str(self.services["app"]))
        self.assertEqual(pg["volumes"][0]["source"], "/srv/data/foodsy/postgres")
        self.assertEqual(self.services["app"]["depends_on"]["pg"], {"condition": "service_healthy", "required": False})
        self.assertIn("healthcheck", pg)
        # the application password is created by the init script from pg.env, never written in the compose file
        self.assertIn("$$FOODSY_APP_PASSWORD", self.doc["configs"]["pg_init"]["content"])

    def test_the_root_password_file_is_read_by_the_database_only(self):
        self.assertEqual(self.services["db"]["env_file"], ["/srv/foodsy/db.env"])
        self.assertNotIn("/srv/foodsy/db.env", self.services["app"].get("env_file", []))
        self.assertNotIn("MYSQL_ROOT_PASSWORD", str(self.services["app"]))

    def test_no_service_publishes_a_port(self):
        for name, service in self.services.items():
            self.assertNotIn("ports", service, name)

    def test_mysql_is_on_the_private_network_only(self):
        self.assertEqual(self.services["db"]["networks"], ["foodsy_net"])
        self.assertNotIn("edge", str(self.services["db"]["networks"]))

    def test_the_app_is_reachable_only_through_the_edge_alias(self):
        nets = self.services["app"]["networks"]
        self.assertEqual(nets["edge"]["aliases"], ["foodsy-app"])
        self.assertEqual(self.doc["networks"]["edge"], {"external": True, "name": "edge"})

    def test_the_app_waits_for_a_healthy_database_and_the_database_has_a_healthcheck(self):
        self.assertEqual(self.services["app"]["depends_on"]["db"]["condition"], "service_healthy")
        self.assertIn("healthcheck", self.services["db"])

    def test_every_service_has_a_memory_limit_and_rotated_logs(self):
        for name, service in self.services.items():
            self.assertIn("mem_limit", service, name)
            self.assertIn("logging", service, name)

    def test_the_database_buffer_pool_fits_its_limit(self):
        limit_mb = 1024
        pool = next(c for c in self.services["db"]["command"] if "innodb-buffer-pool-size" in c)
        pool_mb = int(re.search(r"=(\d+)M", pool).group(1))
        self.assertLess(pool_mb, limit_mb * 0.6)

    def test_apache_worker_cap_is_mounted_into_the_app_and_fits_its_512_mib_limit(self):
        # measured locally: 150 workers went over 512 MiB at 120 concurrent requests (OOM); 40 workers peaked at 229 MiB
        self.assertEqual(self.services["app"]["mem_limit"], "512m")
        content = self.doc["configs"]["apache_mpm"]["content"]
        workers = int(re.search(r"MaxRequestWorkers (\d+)", content).group(1))
        self.assertLessEqual(workers, 40)
        mounts = self.services["app"]["configs"]
        self.assertIn({"source": "apache_mpm", "target": "/etc/apache2/conf-enabled/zz-foodsy-mpm.conf"}, mounts)

    def test_data_are_bind_mounts_under_the_foodsy_data_root_and_there_are_no_named_volumes(self):
        self.assertNotIn("volumes", self.doc)
        for name, service in self.services.items():
            for volume in service.get("volumes", []):
                self.assertTrue(volume["source"].startswith("/srv/data/foodsy/"), (name, volume))

    def test_uploads_are_mounted_at_the_laravel_public_storage_and_nothing_else_of_storage(self):
        mounts = {v["target"] for v in self.services["app"]["volumes"]}
        self.assertEqual(mounts, {"/var/www/html/storage/app/public"})

    def test_no_scheduler_or_cron_is_declared(self):
        lowered = self.text.lower()
        self.assertNotIn("cron", lowered)
        self.assertNotIn("schedule:run", lowered)
        self.assertNotIn("schedule", {name for name in self.services})

    def test_no_migration_seed_or_demo_command_runs_at_start(self):
        self.assertNotIn("command", self.services["app"])
        self.assertNotIn("entrypoint", self.services["app"])
        self.assertNotIn("migrate", str(self.services["db"]).lower())


class ComposeRenders(unittest.TestCase):
    """Renders the real file with `docker compose config` when the CLI is present; paths are moved to a temp root."""

    @unittest.skipUnless(shutil.which("docker"), "docker CLI not installed")
    def test_it_renders_with_a_complete_fake_environment(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = pathlib.Path(tmp) / "foodsy"
            data = pathlib.Path(tmp) / "data"
            root.mkdir()
            (data / "storage").mkdir(parents=True)
            text = COMPOSE.read_text(encoding="utf-8")
            text = text.replace("/srv/foodsy/", f"{root}/").replace("/srv/data/foodsy", str(data))
            compose = pathlib.Path(tmp) / "docker-compose.prod.yml"
            compose.write_text(text, encoding="utf-8")
            (root / ".env").write_text("APP_KEY=base64:AAAA\n", encoding="utf-8")
            (root / "db.env").write_text(f"MYSQL_ROOT_PASSWORD={ROOT_PW}\nMYSQL_PASSWORD={APP_PW}\n", encoding="utf-8")
            deploy = pathlib.Path(tmp) / "deploy.env"
            deploy.write_text(f"APP_IMAGE={APP_DIGEST}\nDB_PASSWORD={APP_PW}\n", encoding="utf-8")
            result = subprocess.run(
                ["docker", "compose", "-p", "foodsy", "-f", str(compose), "--env-file", str(deploy), "config", "--quiet"],
                capture_output=True, text=True, timeout=120,
            )
            self.assertEqual(result.returncode, 0, result.stderr)

    @unittest.skipUnless(shutil.which("docker"), "docker CLI not installed")
    def test_it_refuses_to_render_without_the_digest_or_the_password(self):
        with tempfile.TemporaryDirectory() as tmp:
            compose = pathlib.Path(tmp) / "docker-compose.prod.yml"
            compose.write_text(COMPOSE.read_text(encoding="utf-8"), encoding="utf-8")
            deploy = pathlib.Path(tmp) / "deploy.env"
            deploy.write_text("", encoding="utf-8")
            result = subprocess.run(
                ["docker", "compose", "-f", str(compose), "--env-file", str(deploy), "config", "--quiet"],
                capture_output=True, text=True, timeout=120,
            )
            self.assertNotEqual(result.returncode, 0)


def _secret_file(path: pathlib.Path, text: str, mode: int = 0o600) -> None:
    path.write_text(text, encoding="utf-8")
    os.chmod(path, mode)


class Preflight(unittest.TestCase):
    def setUp(self):
        self.tmp = pathlib.Path(tempfile.mkdtemp())
        self.root = self.tmp / "foodsy"
        self.data = self.tmp / "data"
        self.root.mkdir()
        for d in ("mysql", "storage", "backups"):
            (self.data / d).mkdir(parents=True)
        self.env = {
            **os.environ,
            "FOODSY_ROOT": str(self.root),
            "FOODSY_DATA_DIR": str(self.data),
            "FOODSY_STORAGE_UID": str(os.stat(self.data / "storage").st_uid),
        }
        self.write_good()

    def tearDown(self):
        shutil.rmtree(self.tmp, ignore_errors=True)

    def write_good(self, *, root_pw=ROOT_PW, app_pw=APP_PW, deploy_pw=APP_PW, image=APP_DIGEST,
                   app_mode=0o600, db_mode=0o600, deploy_mode=0o600, app_key=True):
        _secret_file(self.root / ".env", ("APP_KEY=base64:AAAA\n" if app_key else "APP_KEY=\n") + "APP_DEBUG=false\n")
        _secret_file(self.root / "db.env", f"MYSQL_ROOT_PASSWORD={root_pw}\nMYSQL_PASSWORD={app_pw}\n", db_mode)
        image_line = f"APP_IMAGE={image}\n" if image else ""
        _secret_file(self.root / "deploy.env", f"{image_line}DB_PASSWORD={deploy_pw}\n", deploy_mode)
        os.chmod(self.root / ".env", app_mode)

    def run_preflight(self):
        return subprocess.run(["bash", str(PREFLIGHT)], capture_output=True, text=True, env=self.env, timeout=60)

    def test_a_complete_environment_passes_and_prints_no_value(self):
        result = self.run_preflight()
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn("preflight ok", result.stdout)
        for secret in (ROOT_PW, APP_PW, "AAAA"):
            self.assertNotIn(secret, result.stdout + result.stderr)

    def test_before_the_first_release_app_image_is_absent_and_that_is_fine(self):
        self.write_good(image="")
        result = self.run_preflight()
        self.assertEqual(result.returncode, 0, result.stderr)

    def test_a_tag_instead_of_a_digest_is_refused(self):
        self.write_good(image="ghcr.io/182marco/foodsy:latest")
        result = self.run_preflight()
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("APP_IMAGE", result.stderr)

    def test_a_world_readable_secret_file_is_refused(self):
        self.write_good(db_mode=0o644)
        result = self.run_preflight()
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("db.env", result.stderr)
        self.assertNotIn(ROOT_PW, result.stderr)

    def test_a_short_password_is_refused_without_printing_it(self):
        self.write_good(root_pw="Tz9", app_pw="Tz9")
        result = self.run_preflight()
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("shorter than", result.stderr)
        self.assertNotIn("Tz9", result.stdout + result.stderr)

    def test_root_and_application_passwords_must_differ(self):
        self.write_good(root_pw=APP_PW, app_pw=APP_PW)
        result = self.run_preflight()
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("must differ", result.stderr)

    def test_the_application_password_must_equal_mysql_password(self):
        self.write_good(deploy_pw="TEST-other-password-0123456789")
        result = self.run_preflight()
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("differs", result.stderr)
        self.assertNotIn("TEST-other-password", result.stderr)

    def test_a_missing_application_key_is_refused(self):
        self.write_good(app_key=False)
        result = self.run_preflight()
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("APP_KEY", result.stderr)

    def test_a_missing_data_directory_is_refused(self):
        shutil.rmtree(self.data / "mysql")
        result = self.run_preflight()
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("mysql", result.stderr)

    def test_the_preflight_never_creates_anything(self):
        shutil.rmtree(self.data / "backups")
        self.run_preflight()
        self.assertFalse((self.data / "backups").exists())


class PrepareDirectories(unittest.TestCase):
    def setUp(self):
        self.tmp = pathlib.Path(tempfile.mkdtemp())
        self.data = self.tmp / "data"
        self.data.mkdir()
        self.env = {**os.environ, "FOODSY_DATA_DIR": str(self.data), "FOODSY_DATA_MOUNT": str(self.tmp),
                    "MOUNTPOINT_CMD": "true", "CHOWN_CMD": "echo chown"}

    def tearDown(self):
        shutil.rmtree(self.tmp, ignore_errors=True)

    def run_prepare(self, *args):
        return subprocess.run(["bash", str(PREPARE), *args], capture_output=True, text=True, env=self.env, timeout=30)

    def test_the_dry_run_changes_nothing(self):
        result = self.run_prepare()
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(list(self.data.iterdir()), [])
        self.assertIn("would create", result.stdout)

    def test_apply_creates_the_missing_directories_and_leaves_existing_content_alone(self):
        (self.data / "storage").mkdir()
        keep = self.data / "storage" / "keep.jpg"
        keep.write_text("x", encoding="utf-8")
        result = self.run_prepare("--apply")
        self.assertEqual(result.returncode, 0, result.stderr)
        for d in ("mysql", "storage", "backups"):
            self.assertTrue((self.data / d).is_dir(), d)
        self.assertEqual(keep.read_text(encoding="utf-8"), "x")
        self.assertIn("33:33", result.stdout)

    def test_an_unmounted_volume_is_refused(self):
        self.env["MOUNTPOINT_CMD"] = "false"
        result = self.run_prepare("--apply")
        self.assertNotEqual(result.returncode, 0)
        self.assertEqual(list(self.data.iterdir()), [])

    def test_an_unknown_argument_prints_usage(self):
        result = self.run_prepare("--force")
        self.assertEqual(result.returncode, 2)


class Backup(unittest.TestCase):
    """mysql_backup.sh with a fake `docker` that prints a dump; the root password must never reach the host command."""

    # hex rows do not compress well, so the compressed dump is above the size floor of the script
    DUMP = "-- MySQL dump (test)\nCREATE TABLE t (id int);\n" + "".join(
        f"INSERT INTO t VALUES ('{os.urandom(32).hex()}');\n" for _ in range(300)) + \
        "-- Dump completed on 2026-12-06\n"

    def setUp(self):
        self.tmp = pathlib.Path(tempfile.mkdtemp())
        self.root = self.tmp / "foodsy"
        self.data = self.tmp / "data"
        (self.data / "backups").mkdir(parents=True)
        self.root.mkdir()
        (self.root / "docker-compose.prod.yml").write_text("name: foodsy\n", encoding="utf-8")
        (self.root / "deploy.env").write_text("APP_IMAGE=x\n", encoding="utf-8")
        self.log = self.tmp / "docker.log"
        self.fake = self.tmp / "bin"
        self.fake.mkdir()
        self.dump_file = self.tmp / "dump.txt"
        self.dump_file.write_text(self.DUMP, encoding="utf-8")
        docker = self.fake / "docker"
        docker.write_text(
            "#!/usr/bin/env bash\n"
            f"echo \"$*\" >> '{self.log}'\n"
            f"cat '{self.dump_file}'\n",
            encoding="utf-8",
        )
        os.chmod(docker, 0o755)
        self.env = {
            **os.environ,
            "PATH": f"{self.fake}:{os.environ['PATH']}",
            "FOODSY_ROOT": str(self.root),
            "FOODSY_DATA_DIR": str(self.data),
            "FOODSY_COMPOSE_FILE": str(self.root / "docker-compose.prod.yml"),
            "FOODSY_DEPLOY_ENV": str(self.root / "deploy.env"),
        }

    def tearDown(self):
        shutil.rmtree(self.tmp, ignore_errors=True)

    def run_backup(self):
        return subprocess.run(["bash", str(BACKUP)], capture_output=True, text=True, env=self.env, timeout=60)

    def test_a_complete_dump_is_kept_with_a_checksum_and_the_password_stays_in_the_container(self):
        result = self.run_backup()
        self.assertEqual(result.returncode, 0, result.stderr)
        dumps = list((self.data / "backups").glob("foodsy-*.sql.gz"))
        self.assertEqual(len(dumps), 1)
        with gzip.open(dumps[0], "rt", encoding="utf-8") as fh:
            self.assertIn("Dump completed", fh.read())
        self.assertTrue(dumps[0].with_name(dumps[0].name + ".sha256").exists())
        calls = self.log.read_text(encoding="utf-8")
        self.assertIn("exec -T db sh -c", calls)
        self.assertIn("$MYSQL_ROOT_PASSWORD", calls)
        self.assertNotIn(ROOT_PW, calls + result.stdout + result.stderr)

    def test_a_truncated_dump_is_refused_and_no_partial_file_is_left(self):
        self.dump_file.write_text(self.DUMP.replace("-- Dump completed", "-- cut"), encoding="utf-8")
        result = self.run_backup()
        self.assertNotEqual(result.returncode, 0)
        self.assertEqual(list((self.data / "backups").iterdir()), [])

    def test_an_existing_backup_is_never_overwritten(self):
        result = self.run_backup()
        self.assertEqual(result.returncode, 0, result.stderr)
        first = next((self.data / "backups").glob("foodsy-*.sql.gz"))
        before = first.read_bytes()
        self.run_backup()  # same second: refused; another second: a new file. Either way the first one is untouched
        self.assertEqual(first.read_bytes(), before)

    def test_arguments_are_refused(self):
        result = subprocess.run(["bash", str(BACKUP), "--all"], capture_output=True, text=True, env=self.env, timeout=60)
        self.assertNotEqual(result.returncode, 0)
        self.assertNotIn("mysqldump", self.log.read_text(encoding="utf-8") if self.log.exists() else "")


if __name__ == "__main__":
    unittest.main()


class DemoCronScript(unittest.TestCase):
    """foodsy_cron.sh with a fake `docker`: it runs foodsy:cron in the app container, never during a release."""

    CRON = SCRIPTS / "foodsy_cron.sh"

    def setUp(self):
        self.tmp = pathlib.Path(tempfile.mkdtemp())
        (self.tmp / "docker-compose.prod.yml").write_text("name: foodsy\n", encoding="utf-8")
        (self.tmp / "deploy.env").write_text("APP_IMAGE=x\n", encoding="utf-8")
        self.log = self.tmp / "docker.log"
        fake = self.tmp / "bin"
        fake.mkdir()
        docker = fake / "docker"
        docker.write_text(f"#!/usr/bin/env bash\necho \"$*\" >> '{self.log}'\nexit ${{FAKE_EXIT:-0}}\n", encoding="utf-8")
        os.chmod(docker, 0o755)
        if not shutil.which("flock"):  # macOS has no flock: a fake that always gets the lock lets the other tests run
            flock = fake / "flock"
            flock.write_text("#!/usr/bin/env bash\nexit 0\n", encoding="utf-8")
            os.chmod(flock, 0o755)
        self.env = {
            **os.environ,
            "PATH": f"{fake}:{os.environ['PATH']}",
            "FOODSY_ROOT": str(self.tmp),
            "FOODSY_COMPOSE_FILE": str(self.tmp / "docker-compose.prod.yml"),
            "FOODSY_DEPLOY_ENV": str(self.tmp / "deploy.env"),
            "FOODSY_LOCK_FILE": str(self.tmp / "release.lock"),
        }

    def tearDown(self):
        shutil.rmtree(self.tmp, ignore_errors=True)

    def run_cron(self, **extra):
        return subprocess.run(["bash", str(self.CRON)], capture_output=True, text=True,
                              env={**self.env, **extra}, timeout=60)

    def test_it_runs_foodsy_cron_in_the_app_container_without_a_tty(self):
        result = self.run_cron()
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn("exec -T app php artisan foodsy:cron", self.log.read_text(encoding="utf-8"))

    def test_the_exit_code_of_artisan_is_returned(self):
        self.assertEqual(self.run_cron(FAKE_EXIT="1").returncode, 1)

    @unittest.skipUnless(shutil.which("flock"), "flock is not installed (Linux only)")
    def test_it_does_nothing_while_a_release_holds_the_lock(self):
        holder = subprocess.Popen(["flock", str(self.tmp / "release.lock"), "sleep", "5"])
        try:
            import time
            time.sleep(0.5)
            result = self.run_cron()
        finally:
            holder.kill()
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn("release is in progress", result.stdout)
        self.assertFalse(self.log.exists())

    def test_the_timer_runs_daily_in_zurich_time_and_catches_up(self):
        timer = (REPO / "deploy/host/foodsy-cron.timer").read_text(encoding="utf-8")
        self.assertIn("Europe/Zurich", timer)
        self.assertIn("Persistent=true", timer)
        service = (REPO / "deploy/host/foodsy-cron.service").read_text(encoding="utf-8")
        self.assertIn("/srv/foodsy/scripts/foodsy_cron.sh", service)
        self.assertNotIn("down", service)
