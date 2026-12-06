"""Release manifest of Foodsy: one commit, one application image pinned by digest.

    python3 release_manifest.py create --commit SHA40 --app IMAGE@sha256:HEX64 --out release.json
    python3 release_manifest.py validate release.json
    python3 release_manifest.py field release.json app|commit

The CI writes the manifest; the VM only reads it (deploy/scripts/pull_release.sh). Standard library only, so the VM
needs nothing beyond python3 to run it.
"""

from __future__ import annotations

import argparse
import json
import re
import sys
from pathlib import Path

SCHEMA = "foodsy-release/1"
KEYS = {"schema", "commit", "app"}
COMMIT_RE = re.compile(r"^[0-9a-f]{40}$")
APP_RE = re.compile(r"^ghcr\.io/182marco/foodsy@sha256:[0-9a-f]{64}$")


def problems(manifest: object) -> list[str]:
    """Every reason the manifest is not acceptable; an empty list means valid."""
    if not isinstance(manifest, dict):
        return ["the manifest is not a JSON object"]
    errors: list[str] = []
    if set(manifest) != KEYS:
        errors.append(f"keys must be exactly {sorted(KEYS)}, found {sorted(manifest)}")
    if manifest.get("schema") != SCHEMA:
        errors.append(f"schema must be {SCHEMA!r}")
    commit = manifest.get("commit")
    if not isinstance(commit, str) or not COMMIT_RE.match(commit):
        errors.append("commit must be 40 lowercase hex characters")
    app = manifest.get("app")
    if not isinstance(app, str) or not APP_RE.match(app):
        errors.append("app must be ghcr.io/182marco/foodsy@sha256:<64 hex>, pinned by digest")
    return errors


def create(commit: str, app: str) -> dict:
    manifest = {"schema": SCHEMA, "commit": commit, "app": app}
    errors = problems(manifest)
    if errors:
        raise ValueError("; ".join(errors))
    return manifest


def _load(path: str) -> object:
    return json.loads(Path(path).read_text(encoding="utf-8"))


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    sub = parser.add_subparsers(dest="command", required=True)

    p_create = sub.add_parser("create")
    p_create.add_argument("--commit", required=True)
    p_create.add_argument("--app", required=True)
    p_create.add_argument("--out", required=True)

    p_validate = sub.add_parser("validate")
    p_validate.add_argument("file")

    p_field = sub.add_parser("field")
    p_field.add_argument("file")
    p_field.add_argument("name", choices=sorted(KEYS))

    args = parser.parse_args(argv)
    if args.command == "create":
        try:
            manifest = create(args.commit, args.app)
        except ValueError as error:
            print(f"release manifest refused: {error}", file=sys.stderr)
            return 1
        Path(args.out).write_text(json.dumps(manifest, indent=2) + "\n", encoding="utf-8")
        return 0

    manifest = _load(args.file)
    errors = problems(manifest)
    if args.command == "validate":
        if errors:
            for error in errors:
                print(f"invalid release manifest: {error}", file=sys.stderr)
            return 1
        print("release manifest valid")
        return 0

    # field: only a valid manifest gives its fields to the deploy script
    if errors:
        print(f"invalid release manifest: {errors[0]}", file=sys.stderr)
        return 1
    print(manifest[args.name])
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
