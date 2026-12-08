"""The release workflow (.github/workflows/cd-release.yml) and its documentation.

The condition of a job is evaluated here with the same contexts GitHub gives it, so each case checks a value, not a
sentence of text. Nothing is run against GitHub: no network, no secrets.
"""

from __future__ import annotations

import re
import subprocess
import unittest
from pathlib import Path

import yaml

ROOT = Path(__file__).resolve().parents[3]
WORKFLOW = ROOT / ".github" / "workflows" / "cd-release.yml"
README = ROOT / "deploy" / "README.md"
PROGRESS = ROOT / "CI_CD_PROGRESS.md"

CONTEXT_REF = re.compile(r"\b(?:vars|github)(?:\.[A-Za-z_]\w*)+")


def evaluate(expression: str, context: dict) -> bool:
    """GitHub expression (the subset used by the job conditions) with the given contexts. Unknown contexts fail."""

    def value(match: re.Match) -> str:
        key = match.group(0)
        if key not in context:
            raise KeyError(f"the test does not provide the context {key}")
        return repr(context[key])

    python = CONTEXT_REF.sub(value, expression)
    python = python.replace("&&", " and ").replace("||", " or ")
    return bool(eval(python, {"__builtins__": {}}, {}))


def event(name: str, ref: str = "refs/heads/main", cd: str = "true", **workflow_run) -> dict:
    return {
        "vars.CD_ENABLED": cd,
        "github.event_name": name,
        "github.ref": ref,
        "github.event.workflow_run.conclusion": workflow_run.get("conclusion"),
        "github.event.workflow_run.event": workflow_run.get("event"),
        "github.event.workflow_run.head_branch": workflow_run.get("head_branch"),
    }


class CdReleaseWorkflowTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.doc = yaml.safe_load(WORKFLOW.read_text(encoding="utf-8"))
        cls.jobs = cls.doc["jobs"]
        cls.release_if = cls.jobs["release"]["if"]
        cls.refuse_if = cls.jobs["refuse-branch"]["if"]

    # ---- trigger from main: unchanged and still approved by the environment ----

    def test_yaml_is_valid_and_has_both_jobs(self):
        self.assertEqual(set(self.jobs), {"refuse-branch", "release"})

    def test_manual_dispatch_from_main_releases(self):
        self.assertTrue(evaluate(self.release_if, event("workflow_dispatch", "refs/heads/main")))

    def test_automatic_release_after_green_push_to_main_is_kept(self):
        ctx = event("workflow_run", conclusion="success", event="push", head_branch="main")
        self.assertTrue(evaluate(self.release_if, ctx))

    def test_release_stays_behind_the_production_environment(self):
        self.assertEqual(self.jobs["release"]["environment"], "production")

    def test_no_release_while_cd_enabled_is_not_true(self):
        # the refusal job has no release in it: it stays visible even when CD is off
        for cd in ("false", "", "None"):
            with self.subTest(cd=cd):
                self.assertFalse(evaluate(self.release_if, event("workflow_dispatch", cd=cd)))
                self.assertFalse(evaluate(self.release_if, event("workflow_run", conclusion="success", event="push", head_branch="main", cd=cd)))

    def test_automatic_release_only_for_a_successful_push_on_main(self):
        cases = {
            "failed CI": event("workflow_run", conclusion="failure", event="push", head_branch="main"),
            "pull request": event("workflow_run", conclusion="success", event="pull_request", head_branch="main"),
            "push on a branch": event("workflow_run", conclusion="success", event="push", head_branch="ci-cd-progress"),
        }
        for name, ctx in cases.items():
            with self.subTest(case=name):
                self.assertFalse(evaluate(self.release_if, ctx))

    # ---- dispatch from any other branch: refused before build, login or push ----

    def test_dispatch_from_other_refs_never_releases(self):
        refs = ["refs/heads/ci-cd-progress", "refs/heads/main-copy", "refs/heads/feature/x", "refs/tags/v1", "refs/pull/47/merge"]
        for ref in refs:
            with self.subTest(ref=ref):
                self.assertFalse(evaluate(self.release_if, event("workflow_dispatch", ref)))

    def test_dispatch_from_other_refs_is_refused_by_its_own_job(self):
        for ref in ["refs/heads/ci-cd-progress", "refs/tags/v1"]:
            with self.subTest(ref=ref):
                self.assertTrue(evaluate(self.refuse_if, event("workflow_dispatch", ref)))
        self.assertFalse(evaluate(self.refuse_if, event("workflow_dispatch", "refs/heads/main")))
        self.assertFalse(evaluate(self.refuse_if, event("workflow_run", conclusion="success", event="push", head_branch="main")))

    def test_refuse_job_has_no_environment_and_no_permission(self):
        job = self.jobs["refuse-branch"]
        self.assertNotIn("environment", job, "an environment would ask for an approval before the refusal")
        self.assertEqual(job["permissions"], {})

    def test_refuse_job_exits_non_zero_and_writes_nothing(self):
        run = self.jobs["refuse-branch"]["steps"][0]["run"]
        result = subprocess.run(
            ["bash", "-c", run],
            env={"GITHUB_REF": "refs/heads/ci-cd-progress", "PATH": "/usr/bin:/bin"},
            capture_output=True,
            text=True,
            check=False,
        )
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("refs/heads/main", result.stderr)
        self.assertIn("Nothing was built or pushed", result.stderr)

    # ---- structure: who may publish, and the order of the gates ----

    def test_only_the_release_job_logs_in_or_pushes(self):
        for name, job in self.jobs.items():
            if name == "release":
                continue
            text = yaml.safe_dump(job)
            with self.subTest(job=name):
                self.assertNotIn("login-action", text)
                self.assertNotIn("build-push-action", text)
                self.assertNotIn("packages: write", text)

    def test_only_the_release_job_can_write_packages(self):
        self.assertEqual(self.jobs["release"]["permissions"]["packages"], "write")

    def test_green_ci_check_comes_before_any_login_or_build(self):
        names = [step.get("name", step.get("uses", "")) for step in self.jobs["release"]["steps"]]
        gate = next(i for i, n in enumerate(names) if "green CI" in n)
        first_publish = next(i for i, n in enumerate(names) if "login-action" in n or "build-push-action" in n)
        self.assertLess(gate, first_publish)

    def test_release_job_pins_the_release_sha_to_the_checked_commit(self):
        checkout = next(s for s in self.jobs["release"]["steps"] if str(s.get("uses", "")).startswith("actions/checkout"))
        self.assertEqual(checkout["with"]["ref"], "${{ env.RELEASE_SHA }}")


class CdReleaseDocumentationTest(unittest.TestCase):
    def test_no_document_tells_to_release_from_a_working_branch(self):
        forbidden = [
            "dal branch con la CI verde",
            "lancio `cd-release` dal branch",
            "non ha `workflow_dispatch`",
            "non ha workflow_dispatch",
            "parte solo su push a `main`, non",
        ]
        for path in [README, PROGRESS, ROOT / "AGENTS.md"]:
            text = path.read_text(encoding="utf-8")
            for phrase in forbidden:
                with self.subTest(file=path.name, phrase=phrase):
                    self.assertNotIn(phrase, text)

    def test_the_runbook_describes_the_release_from_main(self):
        text = README.read_text(encoding="utf-8")
        self.assertIn("refs/heads/main", text)
        self.assertIn("da `main`", text)
        self.assertIn("foodsy-release.service", text, "the first deploy goes through the service, not by hand")

    def test_the_progress_file_describes_the_manual_trigger(self):
        text = PROGRESS.read_text(encoding="utf-8")
        self.assertIn("workflow_dispatch", text)
        self.assertIn("refs/heads/main", text)


if __name__ == "__main__":
    unittest.main()


class CdDocumentationConsistencyTest(unittest.TestCase):
    """The runbook and the checkpoint must not present known-wrong checks or a disabled CD as the plan."""

    def test_api_ping_is_never_a_passing_check(self):
        for path in [README, PROGRESS]:
            text = path.read_text(encoding="utf-8")
            with self.subTest(file=path.name):
                self.assertNotIn("`/api/ping` 200", text)
                self.assertNotIn("/api/ping` 200", text)

    def test_the_documented_api_check_is_a_real_json_route(self):
        self.assertIn("/api/types", README.read_text(encoding="utf-8"))
        self.assertIn("/api/types", PROGRESS.read_text(encoding="utf-8"))

    def test_no_document_suggests_turning_cd_off_after_the_first_release(self):
        for path in [README, PROGRESS]:
            text = path.read_text(encoding="utf-8")
            with self.subTest(file=path.name):
                self.assertNotIn("riportare `CD_ENABLED=false`", text)
                self.assertNotIn("CD_ENABLED=false` dopo", text)

    def test_the_runbook_describes_the_mysql_recreation_risk(self):
        text = README.read_text(encoding="utf-8")
        self.assertIn("Ricreazione del container MySQL", text)
        self.assertIn("db.env", text)
