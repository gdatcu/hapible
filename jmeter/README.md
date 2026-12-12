# Hapible performance test (JMeter 5.x)

`Hapible_Performance_Test.jmx` load-tests the API with four realistic scenarios:

| Group | Default users | Flow |
|---|---|---|
| setUp | 1 | register employer, log in, create a job (shared with all threads) |
| Anonymous visitors | 20 | `GET /jobs` with think time |
| Candidates | 10 | register → login → browse → profile → **apply with resume upload** → my applications |
| Employers | 3 | applicants list, status filter, daily statistics |
| tearDown | 1 | admin login, delete the perf employer (cascades all test data) |

Every sampler has status and JSON assertions. Each candidate iteration uses a fresh unique user.

## Run (non-GUI, with HTML report)
```bash
cd jmeter
jmeter -n -t Hapible_Performance_Test.jmx -l results.jtl -e -o report \
  -Jhost=localhost -Jport=8080 -JadminPass='ChangeMe!123'
```
Open `report/index.html`. Delete `results.jtl` and `report/` before re-running.

## Properties (`-Jname=value`)
| Property | Default | |
|---|---|---|
| `protocol` / `host` / `port` / `basePath` | http / localhost / 8080 / /api | target |
| `browseUsers` / `candidateUsers` / `employerUsers` | 20 / 10 / 3 | concurrent threads per group |
| `rampUp` | 30 | seconds |
| `duration` | 120 | seconds each group runs |
| `adminUser` / `adminPass` | admin / ChangeMe!123 | used by tearDown |
| `resume` | sample-resume.pdf | file to upload (run from this folder) |

Quick smoke test: `-JbrowseUsers=5 -JcandidateUsers=3 -JemployerUsers=1 -JrampUp=3 -Jduration=15`.

## Notes
- Run with a JDK the bundled Groovy supports — **Java 8/11/17**. On Java 21+ the JSR223 scripts fail
  (`Unsupported class file major version`), which breaks the setUp/candidate groups.
- Registration and login use bcrypt, so they are CPU-heavy by design; expect them to be the slowest requests.
- The shared setUp job is created **without** `expires_at`, so the API applies its default 21-day expiry
  (`expires_at` must be between today and one year).
- The PHP built-in server (`php -S`) is single-threaded: use Apache/nginx + PHP-FPM for meaningful numbers.
- Don't point this at production without agreeing on it first: it creates users. The tearDown deletes the perf
  employer (cascading its jobs and applications), but the per-iteration candidate accounts are **not** deleted and
  will accumulate across runs.
- Regenerate the JMX with `python3 build_jmx.py`.
