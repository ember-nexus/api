#!/bin/bash
# Replays every suite below this folder, one file after the other; each file is independent.
. "$(dirname "$0")/../lib.sh"
cd "$(dirname "$0")" || exit 1
mapfile -t suites < <(find . -name '*.hurl' | sort)
exec hurl --test --jobs 1 --variable "api_url=$API_URL" --variable "tree_id=$TREE_ID" "${suites[@]}"
