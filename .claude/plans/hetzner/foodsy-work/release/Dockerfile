# Release image of Foodsy: NOT an application. Carries only release.json and the deploy bundle the VM reads.
# CI builds it from a directory release/ (release.json, docker-compose.prod.yml, scripts/deploy_remote.sh). Nothing in it runs.
FROM scratch
COPY release/ /bundle/
