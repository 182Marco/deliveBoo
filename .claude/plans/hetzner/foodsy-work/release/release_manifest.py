#!/usr/bin/env python3
"""Release manifest of Foodsy: create it in CI and validate it on the VM (pure functions, stdlib only).

Same contract as NetflixScout's scripts/release_manifest.py, for one image (app). The manifest is /release.json inside the
release image (GHCR, private). The VM validates it with its own copy of this file, never with the one in the release.

  {
    "schema": 1,
    "project": "foodsy",
    "commit": "<40 hex>",
    "built_at": "<UTC ISO 8601, ends with Z>",
    "images": {"app": "<FOODSY_REPO>@sha256:<64 hex>"}
  }

FOODSY_REPO is a decision still open (plan section 33): the default below is a PLACEHOLDER to be confirmed by the owner.
"""

from __future__ import annotations

import argparse
import datetime as _dt
import json
import os
import re
import sys
from dataclasses import dataclass
from pathlib import Path

PROJECT = "foodsy"
SCHEMA = 1
REPO = os.environ.get("FOODSY_GHCR_REPO", "ghcr.io/182marco/foodsy")
COMMIT_RE = re.compile(r"^[0-9a-f]{40}$")
BUILT_AT_RE = re.compile(r"^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$")


class ManifestError(ValueError):
    """The manifest is not a valid release of this project."""


@dataclass(frozen=True)
class ReleaseRefs:
    app: str
    commit: str


def _expect(condition: bool, message: str) -> None:
    if not condition:
        raise ManifestError(message)


def validate(data: object, repo: str | None = None) -> ReleaseRefs:
    repo = repo or REPO
    _expect(isinstance(data, dict), "manifest is not a JSON object")
    _expect(set(data) == {"schema", "project", "commit", "built_at", "images"}, f"unexpected keys: {sorted(data)}")
    _expect(data["schema"] == SCHEMA, f"unsupported schema {data['schema']!r}")
    _expect(data["project"] == PROJECT, f"manifest is for project {data['project']!r}, not {PROJECT!r}")
    _expect(isinstance(data["commit"], str) and COMMIT_RE.match(data["commit"]) is not None, "commit is not a 40-hex sha")
    _expect(isinstance(data["built_at"], str) and BUILT_AT_RE.match(data["built_at"]) is not None, "built_at is not UTC ISO 8601")
    images = data["images"]
    _expect(isinstance(images, dict) and set(images) == {"app"}, "images must hold exactly app")
    ref = images["app"]
    _expect(isinstance(ref, str) and re.match(r"^[a-z0-9._/:-]+@sha256:[0-9a-f]{64}$", ref) is not None,
            "app is not a digest reference")
    _expect(ref.split("@", 1)[0] == repo, f"app comes from {ref.split('@', 1)[0]!r}, expected {repo!r}")
    return ReleaseRefs(app=ref, commit=data["commit"])


def create(commit: str, app: str, built_at: str | None = None, repo: str | None = None) -> dict:
    data = {
        "schema": SCHEMA,
        "project": PROJECT,
        "commit": commit,
        "built_at": built_at or _dt.datetime.now(_dt.timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ"),
        "images": {"app": app},
    }
    validate(data, repo)
    return data


def main(argv: list[str]) -> int:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    sub = parser.add_subparsers(dest="command", required=True)
    c = sub.add_parser("create")
    c.add_argument("--commit", required=True)
    c.add_argument("--app", required=True)
    c.add_argument("--out", required=True, type=Path)
    v = sub.add_parser("validate")
    v.add_argument("file", type=Path)
    args = parser.parse_args(argv)
    try:
        if args.command == "create":
            args.out.write_text(json.dumps(create(args.commit, args.app), indent=2, sort_keys=True) + "\n", encoding="utf-8")
            print(f"manifest written: {args.out}")
            return 0
        try:
            data = json.loads(args.file.read_text(encoding="utf-8"))
        except (OSError, json.JSONDecodeError) as error:
            raise ManifestError(f"cannot read {args.file}: {error.__class__.__name__}") from None
        refs = validate(data)
        print(refs.app)
        print(refs.commit)
        return 0
    except ManifestError as error:
        print(f"invalid release manifest: {error}", file=sys.stderr)
        return 1


if __name__ == "__main__":
    raise SystemExit(main(sys.argv[1:]))
