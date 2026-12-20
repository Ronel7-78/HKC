#!/usr/bin/env bash
set -euo pipefail

: "${HKC_VPS_HOST:?Définir HKC_VPS_HOST (IP ou nom du VPS).}"
HKC_VPS_USER="${HKC_VPS_USER:-root}"

# Grafana est dans Docker. Le tunnel écoute uniquement sur la passerelle Docker
# locale, pas sur toutes les interfaces réseau du PC.
unset DOCKER_HOST
DOCKER_GATEWAY="$(docker network inspect bridge --format '{{(index .IPAM.Config 0).Gateway}}')"

exec ssh -N \
  -o ExitOnForwardFailure=yes \
  -o ServerAliveInterval=30 \
  -o ServerAliveCountMax=3 \
  -L "${DOCKER_GATEWAY}:3100:127.0.0.1:3100" \
  "${HKC_VPS_USER}@${HKC_VPS_HOST}"
