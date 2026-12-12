# Hapible Postman kit

| File | Purpose |
|---|---|
| `Hapible.postman_collection.json` | 50 requests in 6 folders, with docs, pre-request + test scripts |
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
Each run creates unique users (`runId`) and deletes them in the *Cleanup* folder, so it is safe to repeat.
