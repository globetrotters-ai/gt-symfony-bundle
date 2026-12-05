#!/usr/bin/env bash
# Re-vendors tests/Fixtures/apex-conformance-vectors.json, byte for byte, from a
# local checkout of the Globetrotters backend (docs/contracts/).
#
#   make sync-vectors [ARGS="--backend <path> --allow-stale"]
#   bin/sync-conformance-vectors.sh [--backend <path>] [--allow-stale]
#
# The backend is --backend, else $GT_BACKEND_DIR, else the nearest sibling
# directory holding docs/contracts/apex-conformance-vectors.json, walking up
# from this repo (so it works from a worktree too). ApexConformanceVectorsSyncTest
# looks it up the same way.
set -euo pipefail

contract=docs/contracts/apex-conformance-vectors.json
root=$(cd "$(dirname "$0")/.." && pwd)
fixture=$root/tests/Fixtures/apex-conformance-vectors.json

backend=""
allow_stale=0
while [ $# -gt 0 ]; do
    case "$1" in
        --backend)
            backend=${2:?--backend needs a path}
            shift 2
            ;;
        --allow-stale)
            allow_stale=1
            shift
            ;;
        -h | --help)
            sed -n '2,11p' "$0" | sed 's/^# \{0,1\}//'
            exit 0
            ;;
        *)
            echo "Unknown argument: $1" >&2
            exit 2
            ;;
    esac
done

if [ -z "$backend" ]; then
    backend=${GT_BACKEND_DIR:-}
fi
if [ -z "$backend" ]; then
    dir=$root
    while [ "$dir" != / ] && [ -z "$backend" ]; do
        parent=$(dirname "$dir")
        for candidate in "$parent"/*; do
            if [ "$candidate" != "$dir" ] && [ -f "$candidate/$contract" ]; then
                backend=$candidate
                break
            fi
        done
        dir=$parent
    done
fi
if [ -z "$backend" ]; then
    echo "❌ No backend checkout found: pass --backend <path> or set GT_BACKEND_DIR." >&2
    exit 1
fi
backend=$(cd "$backend" && pwd)
if [ ! -f "$backend/$contract" ]; then
    echo "❌ $backend has no $contract." >&2
    exit 1
fi

echo "backend: $backend @ $(git -C "$backend" rev-parse --short HEAD 2>/dev/null || echo '?')"

# The default backend is whatever checkout sits beside this repo, often one
# nobody has pulled: copying from it would roll the vectors back. Refuse a
# checkout that lacks the last-fetched origin/main.
if ! git -C "$backend" merge-base --is-ancestor origin/main HEAD 2>/dev/null; then
    if [ "$allow_stale" -ne 1 ]; then
        echo "❌ $backend HEAD does not contain origin/main: pull it, pass --backend <an up-to-date checkout>, or --allow-stale." >&2
        exit 1
    fi
    echo "⚠️  $backend HEAD does not contain origin/main (--allow-stale)."
fi

if cmp -s "$backend/$contract" "$fixture"; then
    echo "✅ tests/Fixtures/apex-conformance-vectors.json is already up to date."
    exit 0
fi
cp "$backend/$contract" "$fixture"
echo "✅ Updated tests/Fixtures/apex-conformance-vectors.json: run make test."
