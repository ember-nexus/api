#!/bin/bash
# litmus, the WebDAV compliance test suite of the neon library. It runs anonymously, as there is no basic auth yet.
#
# Some tests are expected to fail, as the API deliberately differs from RFC 4918, see the list below and
# docs/src/data/pages/03-reference/12-webdav.mdx. The run fails if any other test fails, and if one of the listed tests
# passes, so that the list stays up to date.
. "$(dirname "$0")/../lib.sh"
create_sandbox litmus

# litmus 0.18 has the optional suites `protected` (protected directories, a feature of other servers) and `lockbomb`
# (stress test, did not finish within minutes), they are not run
SUITES="basic copymove props locks http"

# `<suite> <number of the test>. <name>`
EXPECTED=$(sort <<'LIST'
props 5. propset
props 7. propextended
props 29. propmanyns
props 30. propget
locks 10. owner_modify
locks 25. owner_modify
locks 32. owner_modify
LIST
)
# - props and owner_modify: the server stores no dead properties, PROPPATCH can't set any; `propextended` fails as the
#   403 of that PROPPATCH is a problem detail, whose content type litmus 0.18 verifies

cd "$WORK_DIR" || exit 1
TESTS="$SUITES" litmus --keep-going "$SANDBOX_URL/" | tee litmus.log

# every suite has to reach its summary, otherwise litmus stopped early
for suite in $SUITES; do
    grep -q "<- summary for \`$suite'" litmus.log || { echo "litmus did not finish the suite '$suite'" >&2; exit 1; }
done

# the lines of litmus repeat the number and name of the test, the part in front of `FAIL` is used
actual=$(awk '
    /^-> running `/ { suite = $3; gsub(/[`\047:]/, "", suite) }
    match($0, /[0-9]+\. [a-z_0-9]+\.* FAIL/) { test = substr($0, RSTART, RLENGTH); sub(/\.* FAIL$/, "", test); print suite " " test }
' litmus.log | sort)

if [ "$actual" != "$EXPECTED" ]; then
    echo
    echo "Failed tests differ from the expected ones ('<' expected but passed, '>' unexpected failure):" >&2
    diff <(echo "$EXPECTED") <(echo "$actual") >&2
    exit 1
fi
echo
echo "litmus: only the expected failures."
