# Hapible Postman kit

| File | Purpose |
|---|---|
| `Hapible.postman_collection.json` | 71 requests in 6 folders, with docs, pre-request + test scripts |
| `Hapible.local.postman_environment.json` | `http://localhost:8080/api` |
| `Hapible.production.postman_environment.json` | template: set `baseUrl` and `adminPass` |
| `sample-resume.pdf` | file used by the apply requests |
| `build_postman.py` | regenerates the JSON files (`python3 build_postman.py`) |

## Use in Postman
Import the collection and an environment, select the environment, then run the collection (Runner). The first run needs the correct `adminPass`.
For the file upload, if Postman can't find `sample-resume.pdf`, re-select it in the *resume* field (or set Settings → working directory to this folder).

## Use in CI (Newman)
```
npx newman run Hapible.postman_collection.json -e Hapible.local.postman_environment.json --working-dir .
```

## Dynamic E2E flow

The collection is self-contained and repeatable — no hardcoded ids, emails or tokens:

- A collection pre-request script generates a unique `runId`; every created user/job/application is `runId`-suffixed, so repeated runs never collide.
- Each request **consumes the variables produced by earlier requests** (`employerToken`, `jobId`, `applicationId`, …). Responses store their ids/tokens into the environment via test scripts.
- If a request runs **without its predecessor** (standalone, re-run, or out of order), its pre-request script **bootstraps the missing value through the API** — registering a user, logging in, or creating a job — before the request is sent. Each helper is a no-op when the value already exists, so an in-order run (folders 1 → 6) is unaffected.
- Run the whole collection top to bottom and re-run it as often as you like; **6. Cleanup** removes the users created that run.

Known limits:
- Applying needs a resume **file**, and the sandbox's `pm.sendRequest` cannot upload files, so `applicationId` (and the requests that depend on it) can't be bootstrapped standalone — run **3. Applications → Apply to job** first. Everything else self-bootstraps.
- `sample-resume.pdf` must be reachable for the apply requests, so run Newman with `--working-dir postman` (or point Postman's working directory at this folder).

