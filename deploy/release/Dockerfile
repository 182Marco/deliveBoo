# Release image of Foodsy: NO application code, only what the VM needs to deploy a release
# (deploy/scripts/pull_release.sh reads it with `docker create` + `docker cp`). Built by cd-release.yml after the
# application image is pushed, with the bundle in ./release/ (manifest, compose file, deploy scripts).
FROM scratch
COPY release/ /release/
