#!/usr/bin/env bash
# Runs the POS integration tests on a booted iOS simulator under a watchdog, one
# `flutter test` run per test file (CI job integration-ios in .github/workflows/pos-app.yml).
#
#   tool/ios_integration_test.sh <simulator-udid> <log-dir>
#
# Why a watchdog: `flutter test` on an iOS simulator finds the app's Dart VM Service by
# reading `xcrun simctl spawn <udid> log stream`. The tool starts that log stream without
# waiting for it to attach, launches the app, and then waits for the "Dart VM Service is
# listening on" line without a timeout (flutter_tools lib/src/ios/simulators.dart, startApp).
# When the app prints that line before the log stream is attached (a loaded CI machine
# right after an Xcode build), the line is missed and the run hangs silently until the job
# limit. See docs/GO-LIVE.md (B11).
#
# The watchdog:
#   - A launch stall (no output at all for POS_IT_LAUNCH_STALL_SECONDS after "Xcode build
#     done") means no test of that file has started. The run is killed, the diagnostics are
#     printed, and the file is run again, at most POS_IT_LAUNCH_ATTEMPTS times in total.
#   - Anything else that exceeds POS_IT_ATTEMPT_SECONDS is killed and reported as a failure.
#   - Test failures are never retried.
# Each test has its own timeout as well (posTestTimeout in integration_test/support).
#
# The macOS runner has no GNU `timeout`, so the watchdog polls in plain bash (3.2 compatible).
set -uo pipefail

udid=${1:?usage: $0 <simulator-udid> <log-dir>}
logs=${2:?usage: $0 <simulator-udid> <log-dir>}
launch_stall=${POS_IT_LAUNCH_STALL_SECONDS:-360}
attempt_limit=${POS_IT_ATTEMPT_SECONDS:-1200}
launch_attempts=${POS_IT_LAUNCH_ATTEMPTS:-3}
bundle_id=app.eventos.eventosPos

cd "$(dirname "$0")/.." || exit 1
mkdir -p "$logs"

kill_tree() {
  local child
  for child in $(pgrep -P "$1"); do kill_tree "$child"; done
  kill -TERM "$1" 2>/dev/null
}

size_of() { wc -c <"$1" | tr -d ' '; }

diagnose() { # <log> <what happened>
  echo "::group::Diagnostics: $2"
  echo "--- Is the app running on the simulator?"
  xcrun simctl spawn "$udid" launchctl list 2>&1 | grep -i "$bundle_id" || echo "(not running)"
  echo "--- VM Service lines in the simulator log, last 10 minutes. If the app printed one that"
  echo "    flutter did not report, flutter missed it: the log stream race described in $0."
  xcrun simctl spawn "$udid" log show --last 10m --style compact \
    --predicate 'eventMessage CONTAINS "Dart VM Service" OR eventMessage CONTAINS "Dart VM service"' 2>&1 | tail -n 20
  echo "--- Processes started by flutter at the time of the kill"
  pgrep -lf 'flutter_tools|xcrun|simctl|xcodebuild' | cut -c1-240
  echo "::endgroup::"
}

# Runs one attempt and sets $result to passed, failed, stalled or timeout.
run_once() { # <test file> <log>
  local file=$1 log=$2 pid tailpid start now size last_size last_change built=""
  : >"$log"
  flutter test "$file" -d "$udid" --dart-define=POS_TEST_IOS_SIMULATOR=true >"$log" 2>&1 &
  pid=$!
  tail -n +1 -f "$log" &
  tailpid=$!
  start=$(date +%s)
  last_size=0
  last_change=$start
  result=""
  while kill -0 "$pid" 2>/dev/null; do
    sleep 5
    now=$(date +%s)
    size=$(size_of "$log")
    if [ "$size" != "$last_size" ]; then
      last_size=$size
      last_change=$now
    fi
    if [ -z "$built" ] && grep -q 'Xcode build done' "$log"; then
      built=$size
      last_change=$now
    fi
    # Built, and not a single byte of output since: the app launch was never noticed.
    if [ -n "$built" ] && [ "$size" = "$built" ] && [ $((now - last_change)) -ge "$launch_stall" ]; then
      result=stalled
      break
    fi
    if [ $((now - start)) -ge "$attempt_limit" ]; then
      result=timeout
      break
    fi
  done
  if [ -n "$result" ]; then
    diagnose "$log" "$file: $result after $(($(date +%s) - start))s"
    kill_tree "$pid"
    xcrun simctl terminate "$udid" "$bundle_id" >/dev/null 2>&1
    wait "$pid" 2>/dev/null
  elif wait "$pid"; then
    result=passed
  else
    result=failed
  fi
  sleep 1 # let tail print the last lines
  kill "$tailpid" 2>/dev/null
  wait "$tailpid" 2>/dev/null
}

failed=()
for file in integration_test/*_test.dart; do
  name=$(basename "$file" .dart)
  attempt=1
  while :; do
    echo
    echo "=== $file (attempt $attempt of at most $launch_attempts)"
    run_once "$file" "$logs/$name.$attempt.log"
    case $result in
      passed)
        echo "=== $file: passed"
        break
        ;;
      stalled)
        if [ "$attempt" -lt "$launch_attempts" ]; then
          echo "::warning title=iOS simulator launch stall::$file: flutter test built and launched the app but never saw its VM Service within ${launch_stall}s; no test had started. Running the file again."
          attempt=$((attempt + 1))
          continue
        fi
        echo "::error title=iOS simulator launch stall::$file: flutter test never saw the app's VM Service after the Xcode build, $launch_attempts times in a row; no test of this file ran. See the diagnostics above and the pos-ios-integration-logs artifact."
        ;;
      timeout)
        echo "::error title=iOS integration test timeout::$file: killed after ${attempt_limit}s. See the diagnostics above and the pos-ios-integration-logs artifact."
        ;;
      *)
        echo "::error title=iOS integration test failed::$file: tests failed (output above)."
        ;;
    esac
    failed+=("$file")
    break
  done
done

echo
if [ ${#failed[@]} -gt 0 ]; then
  echo "Failed: ${failed[*]}"
  exit 1
fi
echo "All iOS integration test files passed."
