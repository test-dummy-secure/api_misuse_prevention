#!/usr/bin/env bash
# Create the external Docker bridge network shared by the whole stack.
# Safe to re-run: exits successfully if the network already exists.
set -euo pipefail

SCRIPT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
ROOT_DIR="$(cd -- "${SCRIPT_DIR}/.." && pwd)"
cd "$ROOT_DIR"

ENV_FILE="${ENV_FILE:-.env}"

read_env_value() {
  local key="$1" file="$2" line value
  [[ -f "$file" ]] || return 1
  while IFS= read -r line || [[ -n "$line" ]]; do
    line="${line%$'\r'}"
    [[ -z "$line" || "$line" =~ ^[[:space:]]*# ]] && continue
    [[ "$line" != *=* ]] && continue
    if [[ "${line%%=*}" == "$key" ]]; then
      value="${line#*=}"
      value="${value%\"}"
      value="${value#\"}"
      printf '%s' "$value"
      return 0
    fi
  done < "$file"
  return 1
}

if [[ -z "${NETWORK_NAME:-}" ]]; then
  NETWORK_NAME="$(read_env_value NETWORK_NAME "$ENV_FILE" || true)"
fi
NETWORK_NAME="${NETWORK_NAME:-api-discovery}"

if ! command -v docker >/dev/null 2>&1; then
  echo "error: docker CLI not found on PATH" >&2
  exit 127
fi

if docker network inspect "$NETWORK_NAME" >/dev/null 2>&1; then
  echo "Docker network '$NETWORK_NAME' already exists."
else
  echo "Creating Docker bridge network '$NETWORK_NAME'..."
  docker network create --driver bridge "$NETWORK_NAME"
fi
