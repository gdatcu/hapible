#!/usr/bin/env python3
"""Generates postman/Hapible.postman_collection.json and the environments."""
import json, pathlib, re, uuid

OUT = pathlib.Path(__file__).parent
URL = "{{baseUrl}}"

def js(*lines): return {"type": "text/javascript", "exec": list(lines)}

# Shared pre-request library. Each request that consumes a stored variable gets
# this library plus the calls it needs, prepended to its pre-request script. Every
# helper returns immediately when the value is already present, so an in-order run
# (Setup -> ... -> Cleanup) is unaffected; a standalone or re-run request bootstraps
# what it is missing through the API.
PREREQ_LIB = [
    'function __rid(){return pm.collectionVariables.get("runId");}',
    'function __post(p,b,t){const h={"Content-Type":"application/json"};if(t)h.Authorization="Bearer "+t;return pm.sendRequest({url:pm.environment.get("baseUrl")+p,method:"POST",header:h,body:{mode:"raw",raw:JSON.stringify(b)}});}',
    'async function __user(v,r,e){if(pm.environment.get(v))return;const u=r+"_"+__rid();const b=Object.assign({name:r+" "+__rid(),username:u,email:u+"@example.com",password:pm.environment.get("userPassword"),role:r},e||{});const x=await __post("/register",b);if(x.code===201){pm.environment.set(v,u);pm.environment.set(r+"Id",x.json().id);}}',
    'async function __emp(){await __user("employerUser","employer",{company_name:"Acme "+__rid()});}',
    'async function __cand(){await __user("candidateUser","candidate",{});}',
    'async function __tok(tv,uv,pv,iv,f){if(pm.environment.get(tv))return;if(!pm.environment.get(uv)&&f)await f();const x=await __post("/auth",{username:pm.environment.get(uv),password:pm.environment.get(pv)});if(x.code===200){const j=x.json();pm.environment.set(tv,j.token);pm.environment.set(iv,j.user.id);}}',
    'async function __job(){if(pm.environment.get("jobId"))return;await __emp();await __tok("employerToken","employerUser","userPassword","employerId",__emp);const x=await __post("/jobs",{title:"Bootstrap "+__rid(),description:"pre-request",expires_at:new Date(Date.now()+30*864e5).toISOString().slice(0,10)},pm.environment.get("employerToken"));if(x.code===201)pm.environment.set("jobId",x.json().id);}',
    'async function __temp(){if(pm.environment.get("tempJobId"))return;await __emp();await __tok("employerToken","employerUser","userPassword","employerId",__emp);const x=await __post("/jobs",{title:"Bootstrap temp "+__rid(),description:"delete me"},pm.environment.get("employerToken"));if(x.code===201)pm.environment.set("tempJobId",x.json().id);}',
    'async function __app(){if(pm.environment.get("applicationId"))return;await __cand();await __tok("candidateToken","candidateUser","userPassword","candidateId",__cand);await __job();const s=await pm.sendRequest({url:pm.environment.get("baseUrl")+"/apply",method:"POST",header:{Authorization:"Bearer "+pm.environment.get("candidateToken")},body:{mode:"formdata",formdata:[{key:"job_id",value:pm.environment.get("jobId"),type:"text"},{key:"message",value:"bootstrap",type:"text"},{key:"resume",src:"sample-resume.pdf",type:"file"}]}});if(s.code===201)pm.environment.set("applicationId",s.json().id);}',
]

def _consumed(text):
    """Variables a request relies on: {{var}} in body/url and environment.get("var") in scripts."""
    return set(re.findall(r"\{\{\s*([\w$]+)\s*\}\}", text)) \
        | set(re.findall(r'environment\.get\(\s*"([\w$]+)"', text))

def _all_text(obj):
    if isinstance(obj, str): return obj
    if isinstance(obj, dict): return " ".join(_all_text(v) for v in obj.values())
    if isinstance(obj, list): return " ".join(_all_text(v) for v in obj)
    return ""

def _boot_lines(consumed, extra):
    c = set(consumed) | set(extra or [])
    out = []
    def add(s):
        if s not in out: out.append(s)
    if "adminToken" in c or "adminId" in c:
        add('await __tok("adminToken","adminUser","adminPass","adminId",null);')
    if {"employerToken", "employerId"} & c:
        add('await __tok("employerToken","employerUser","userPassword","employerId",__emp);')
    elif "employerUser" in c:
        add("await __emp();")
    if {"candidateToken", "candidateId"} & c:
        add('await __tok("candidateToken","candidateUser","userPassword","candidateId",__cand);')
    elif "candidateUser" in c:
        add("await __cand();")
    if "jobId" in c: add("await __job();")
    if "tempJobId" in c: add("await __temp();")
    if "applicationId" in c: add("await __app();")
    return out


def req(name, method, path, doc, tests, *, auth="bearer", token="adminToken", body=None, form=None,
        raw=None, query=None, pre=None, headers=None, formdata=None, ensure=None):
    r = {"method": method, "header": list(headers or []), "description": doc,
         "url": {"raw": f"{URL}/{path}", "host": ["{{baseUrl}}"], "path": path.split("/")}}
    if query:
        r["url"]["query"] = [{"key": k, "value": v} for k, v in query]
        r["url"]["raw"] += "?" + "&".join(f"{k}={v}" for k, v in query)
    if auth == "bearer":
        r["auth"] = {"type": "bearer", "bearer": [{"key": "token", "value": "{{%s}}" % token, "type": "string"}]}
    else:
        r["auth"] = {"type": "noauth"}
    if form is not None:
        r["body"] = {"mode": "urlencoded", "urlencoded": [{"key": k, "value": v} for k, v in form]}
    if raw is not None:
        r["body"] = {"mode": "raw", "raw": json.dumps(raw, indent=2), "options": {"raw": {"language": "json"}}}
        r["header"].append({"key": "Content-Type", "value": "application/json"})
    if formdata is not None:
        r["body"] = {"mode": "formdata", "formdata": formdata}
    ev = [{"listen": "test", "script": js(*tests)}]
    if pre: ev.insert(0, {"listen": "prerequest", "script": js(*pre)})
    item = {"name": name, "request": r, "event": ev}
    calls = _boot_lines(_consumed(_all_text(item)), ensure)
    if calls:
        lib = PREREQ_LIB + calls
        existing = next((e for e in ev if e["listen"] == "prerequest"), None)
        if existing:
            existing["script"]["exec"] = lib + existing["script"]["exec"]
        else:
            ev.insert(0, {"listen": "prerequest", "script": js(*lib)})
    return item

def folder(name, desc, items): return {"name": name, "description": desc, "item": items}

STATUS = lambda code, label=None: f'pm.test("Status is {code}", () => pm.response.to.have.status({code}));'
JSON_OK = 'pm.test("Response is JSON", () => pm.response.to.be.json);'
ERR = lambda: 'pm.test("Has error message", () => pm.expect(pm.response.json()).to.have.property("error"));'

def login(name, userVar, passVar, tokenVar, idVar, role, doc):
    return req(name, "POST", "auth", doc, [
        STATUS(200), JSON_OK,
        "const j = pm.response.json();",
        'pm.test("Returns a signed token", () => pm.expect(j.token).to.match(/^[\\w-]+\\.[\\w-]+$/));',
        f'pm.test("Role is {role}", () => pm.expect(j.user.role).to.eql("{role}"));',
        'pm.test("Password is never returned", () => pm.expect(j.user).to.not.have.property("password"));',
        'pm.test("No api_key is returned", () => { pm.expect(j).to.not.have.property("api_key"); pm.expect(j.user).to.not.have.property("api_key"); });',
        f'pm.environment.set("{tokenVar}", j.token);',
        f'pm.environment.set("{idVar}", j.user.id);',
    ], auth="none", raw={"username": "{{%s}}" % userVar, "password": "{{%s}}" % passVar})

def register(name, who, role, extra, doc):
    body = {"name": f"{who.title()} {{{{runId}}}}", "username": f"{who}_{{{{runId}}}}", "email": f"{who}_{{{{runId}}}}@example.com",
            "password": "{{userPassword}}", "role": role}
    body.update(extra)
    return req(name, "POST", "register", doc, [
        STATUS(201), JSON_OK,
        'pm.test("Returns new id", () => pm.expect(pm.response.json().id).to.be.a("number"));',
        f'pm.environment.set("{who}User", "{who}_" + pm.collectionVariables.get("runId"));',
    ], auth="none", raw=body)

# ---------------------------------------------------------------- items
setup = folder("1. Setup & Auth", """Run this folder first. It creates a fresh employer and candidate (unique per run), logs in all three roles and stores the tokens in the environment.

| Variable | Set by |
|---|---|
| `adminToken` / `employerToken` / `candidateToken` | login requests |
| `employerId` / `candidateId` / `adminId` | login requests |""", [
    register("Register employer", "employer", "employer", {"company_name": "Acme {{runId}}"},
             "Creates an employer account. `company_name` is required for employers. Username/email are unique per run via `{{runId}}`."),
    register("Register candidate", "candidate", "candidate", {},
             "Creates a candidate account. (`jobseeker` is accepted as an alias of `candidate`.)"),
    req("Register - duplicate is rejected (409)", "POST", "register", "Registering the same username/email again must fail.", [
        STATUS(409), ERR()], auth="none",
        raw={"name": "Dup", "username": "candidate_{{runId}}", "email": "candidate_{{runId}}@example.com", "password": "{{userPassword}}", "role": "candidate"}, ensure=["candidateUser"]),
    req("Register - weak password (400)", "POST", "register", "Passwords must be at least 8 characters.", [STATUS(400), ERR()], auth="none",
        raw={"name": "X", "username": "weak_{{runId}}", "email": "weak_{{runId}}@example.com", "password": "123", "role": "candidate"}),
    login("Login - admin", "adminUser", "adminPass", "adminToken", "adminId", "admin",
          "Logs in with the seeded admin (`adminUser` / `adminPass` environment variables)."),
    login("Login - employer", "employerUser", "userPassword", "employerToken", "employerId", "employer", "Logs in the employer created above."),
    login("Login - candidate", "candidateUser", "userPassword", "candidateToken", "candidateId", "candidate", "Logs in the candidate created above."),
    req("Login - wrong password (401)", "POST", "auth", "Wrong credentials never reveal whether the user exists.", [STATUS(401), ERR()],
        auth="none", raw={"username": "{{candidateUser}}", "password": "definitely-wrong"}),
    req("Login - missing fields (400)", "POST", "auth", "Username/email and password are required.", [STATUS(400), ERR()], auth="none", raw={}),
    req("Login - 5 failed attempts", "POST", "auth", "Sends a wrong password 5 times for the same (unknown) username. The request repeats itself with `setNextRequest`.", [
        STATUS(401),
        'const n = Number(pm.collectionVariables.get("failCount") || 0) + 1;',
        'pm.collectionVariables.set("failCount", n);',
        'if (n < 5) postman.setNextRequest(pm.info.requestName);',
    ], auth="none", raw={"username": "throttle_{{runId}}", "password": "wrong-password"},
        pre=['if (pm.collectionVariables.get("failRun") !== pm.collectionVariables.get("runId")) {',
             '  pm.collectionVariables.set("failRun", pm.collectionVariables.get("runId"));',
             '  pm.collectionVariables.set("failCount", 0);',
             '}']),
    req("Login - throttled after 5 failures (429)", "POST", "auth", "After 5 failures in 15 minutes for the same username from the same IP, sign-in is blocked (even with any password) and `Retry-After` is set.", [
        STATUS(429), ERR(),
        'pm.test("Has Retry-After header", () => pm.expect(Number(pm.response.headers.get("Retry-After"))).to.be.above(0));',
    ], auth="none", raw={"username": "throttle_{{runId}}", "password": "wrong-password"}),
])

jobs = folder("2. Jobs", "Employers manage their own jobs; admins can manage any job. `GET /jobs` is public.", [
    req("List jobs (public)", "GET", "jobs", "Public list of all jobs with `company_name` and `applicants` count. The client decides what is 'open' (status `active` and not expired).", [
        STATUS(200), JSON_OK,
        "const jobs = pm.response.json();",
        'pm.test("Is an array", () => pm.expect(jobs).to.be.an("array"));',
        'pm.test("Each job has the expected shape", () => jobs.forEach(j => pm.expect(j).to.include.keys("id", "title", "description", "status", "employer_id", "company_name", "work_mode", "employment_type")));',
        'pm.test("Applicant counts are not public", () => jobs.forEach(j => pm.expect(j).to.not.have.property("applicants")));',
        'pm.test("Deactivated jobs are not public", () => jobs.forEach(j => pm.expect(j.status).to.eql("active")));',
    ], auth="none"),
    req("Create job (employer)", "POST", "jobs", "Creates a job owned by the caller. `expires_at` defaults to +21 days (max +1 year). Optional: `location`, `work_mode` (onsite|hybrid|remote), `employment_type` (full_time|part_time|contract|internship|temporary), `salary_min`, `salary_max`, `salary_currency`, `salary_period` (year|month|hour).\n\nStores `jobId`.", [
        STATUS(201), JSON_OK,
        'pm.test("Returns job id", () => pm.expect(pm.response.json().id).to.be.a("number"));',
        'pm.environment.set("jobId", pm.response.json().id);',
    ], token="employerToken", raw={"title": "Senior PHP Engineer {{runId}}", "description": "Build and secure REST APIs.", "expires_at": "{{futureDate}}",
                                   "location": "Bucharest, Romania", "work_mode": "hybrid", "employment_type": "full_time",
                                   "salary_min": 4000, "salary_max": 6000, "salary_currency": "EUR", "salary_period": "month"},
        pre=['pm.variables.set("futureDate", new Date(Date.now() + 30 * 864e5).toISOString().slice(0, 10));']),
    req("Get job by id (public)", "GET", "jobs", "`GET /jobs?id=N` returns one job with all its details.", [
        STATUS(200), JSON_OK,
        "const j = pm.response.json();",
        'pm.test("Is our job", () => pm.expect(j.id).to.eql(pm.environment.get("jobId")));',
        'pm.test("Has the job details", () => { pm.expect(j.location).to.eql("Bucharest, Romania"); pm.expect(j.work_mode).to.eql("hybrid"); pm.expect(j.employment_type).to.eql("full_time"); });',
        'pm.test("Has the salary range", () => { pm.expect(j.salary_min).to.eql(4000); pm.expect(j.salary_max).to.eql(6000); pm.expect(j.salary_currency).to.eql("EUR"); pm.expect(j.salary_period).to.eql("month"); });',
        'pm.test("Applicant count is hidden from the public", () => pm.expect(j).to.not.have.property("applicants"));',
    ], auth="none", query=[("id", "{{jobId}}")]),
    req("Get job - unknown id (404)", "GET", "jobs", "", [STATUS(404), ERR()], auth="none", query=[("id", "999999999")]),
    req("Search jobs - paged", "GET", "jobs", "With `page` and/or `per_page` the response is `{items, total, page, per_page, pages}`. Filters: `q`, `state` (active|expired|inactive|all), `location`, `work_mode`, `employment_type`, `mine=1`, `sort` (new|old|az).", [
        STATUS(200), JSON_OK,
        "const r = pm.response.json();",
        'pm.test("Has paging fields", () => pm.expect(r).to.include.keys("items", "total", "page", "per_page", "pages"));',
        'pm.test("Finds our job", () => pm.expect(r.items.map(j => j.id)).to.include(pm.environment.get("jobId")));',
        'pm.test("Respects per_page", () => { pm.expect(r.per_page).to.eql(5); pm.expect(r.items.length).to.be.at.most(5); });',
        'pm.test("Every result matches the search", () => r.items.forEach(j => pm.expect(j.title + j.description + j.company_name + (j.location || "")).to.include(pm.collectionVariables.get("runId"))));',
    ], auth="none", query=[("q", "{{runId}}"), ("state", "active"), ("work_mode", "hybrid"), ("page", "1"), ("per_page", "5")]),
    req("Search jobs - invalid state (400)", "GET", "jobs", "", [STATUS(400), ERR()], auth="none", query=[("state", "deleted")]),
    req("My jobs (employer)", "GET", "jobs", "`mine=1` returns only the caller's jobs, including inactive ones, with applicant counts.", [
        STATUS(200),
        'pm.test("Only my jobs", () => pm.response.json().forEach(j => pm.expect(j.employer_id).to.eql(Number(pm.environment.get("employerId")))));',
        'pm.test("Owner sees applicant counts", () => pm.response.json().forEach(j => pm.expect(j.applicants).to.be.a("number")));',
    ], token="employerToken", query=[("mine", "1")]),
    req("Create job - title too long (400)", "POST", "jobs", "Titles are limited to 255 characters.", [STATUS(400), ERR()], token="employerToken",
        raw={"title": "{{longTitle}}", "description": "x"}, pre=['pm.variables.set("longTitle", "x".repeat(300));']),
    req("Create job - expiry in the past (400)", "POST", "jobs", "`expires_at` must be between today and one year from now.", [STATUS(400), ERR()], token="employerToken",
        raw={"title": "Past {{runId}}", "description": "x", "expires_at": "2000-01-01"}),
    req("Create job - invalid salary range (400)", "POST", "jobs", "`salary_min` cannot be greater than `salary_max`.", [STATUS(400), ERR()], token="employerToken",
        raw={"title": "Salary {{runId}}", "description": "x", "salary_min": 9000, "salary_max": 1000}),
    req("Create job - invalid work mode (400)", "POST", "jobs", "", [STATUS(400), ERR()], token="employerToken",
        raw={"title": "Mode {{runId}}", "description": "x", "work_mode": "on-the-moon"}),
    req("Create job - candidate is forbidden (403)", "POST", "jobs", "Candidates cannot post jobs.", [STATUS(403), ERR()],
        token="candidateToken", raw={"title": "Nope", "description": "Nope"}),
    req("Create job - no token (401)", "POST", "jobs", "Anonymous callers are rejected.", [STATUS(401), ERR()], auth="none", raw={"title": "Nope", "description": "Nope"}),
    req("Create job - validation (400)", "POST", "jobs", "Title and description are required.", [STATUS(400), ERR()], token="employerToken", raw={"title": ""}),
    req("Update job", "POST", "jobs", "`action=update` edits title, description and expiry of an owned job.", [
        STATUS(200), 'pm.test("Confirms update", () => pm.expect(pm.response.json().success).to.eql("Job updated"));',
    ], token="employerToken", raw={"action": "update", "id": "{{jobId}}", "title": "Senior PHP Engineer (updated) {{runId}}", "description": "Updated description.", "expires_at": "{{futureDate}}"},
        pre=['pm.variables.set("futureDate", new Date(Date.now() + 40 * 864e5).toISOString().slice(0, 10));']),
    req("Update job - non-owner is forbidden (403)", "POST", "jobs", "Ownership is enforced server-side. A candidate token is used here to prove non-owners are rejected (403).", [STATUS(403), ERR()],
        token="candidateToken", raw={"action": "update", "id": "{{jobId}}", "title": "Hijack", "description": "x"}),
    req("Deactivate job", "POST", "jobs", "`action=updateStatus` with `status=inactive`.", [
        STATUS(200), 'pm.test("Message mentions inactive", () => pm.expect(pm.response.json().success).to.include("inactive"));',
    ], token="employerToken", raw={"action": "updateStatus", "id": "{{jobId}}", "status": "inactive"}),
    req("Inactive job is hidden from the public (404)", "GET", "jobs", "Deactivated jobs are visible only to their employer and admins.", [STATUS(404), ERR()],
        auth="none", query=[("id", "{{jobId}}")]),
    req("Inactive job is visible to its employer", "GET", "jobs", "", [
        STATUS(200), 'pm.test("Status is inactive", () => pm.expect(pm.response.json().status).to.eql("inactive"));'],
        token="employerToken", query=[("id", "{{jobId}}")]),
    req("Activate job", "POST", "jobs", "`action=updateStatus` with `status=active`.", [STATUS(200)], token="employerToken",
        raw={"action": "updateStatus", "id": "{{jobId}}", "status": "active"}),
    req("Invalid status (400)", "POST", "jobs", "Only `active` / `inactive` are valid.", [STATUS(400), ERR()], token="employerToken",
        raw={"action": "updateStatus", "id": "{{jobId}}", "status": "hacked"}),
    req("Renew job", "POST", "jobs", "`action=renew` re-activates the job and extends expiry by 21 days.", [STATUS(200)], token="employerToken",
        raw={"action": "renew", "id": "{{jobId}}"}),
    req("Create throw-away job", "POST", "jobs", "Used to demonstrate deletion. Stores `tempJobId`.", [
        STATUS(201), 'pm.environment.set("tempJobId", pm.response.json().id);'],
        token="employerToken", raw={"title": "Temporary {{runId}}", "description": "Delete me."}),
    req("Delete job (no applications)", "DELETE", "jobs", "Jobs without applications can be deleted. Body: `id`.", [
        STATUS(200), 'pm.test("Confirms deletion", () => pm.expect(pm.response.json().success).to.eql("Job deleted"));'],
        token="employerToken", form=[("id", "{{tempJobId}}")]),
])

apps = folder("3. Applications", """Candidates apply once per job with a PDF/DOC/DOCX resume (max 5 MB). Employers/admins review applicants.

> Keep `sample-resume.pdf` next to the collection (it is in the `postman/` folder). In the Postman app, select it in the *resume* field once; Newman needs `--working-dir postman`.""", [
    req("Apply to job (candidate)", "POST", "apply", "Multipart form: `job_id`, `message`, `resume` (file). Stores `applicationId`.", [
        STATUS(201), JSON_OK,
        'pm.test("Returns application id", () => pm.expect(pm.response.json().id).to.be.a("number"));',
        'pm.environment.set("applicationId", pm.response.json().id);',
    ], token="candidateToken", formdata=[
        {"key": "job_id", "value": "{{jobId}}", "type": "text"},
        {"key": "message", "value": "I would love to join the team!", "type": "text"},
        {"key": "resume", "type": "file", "src": "sample-resume.pdf"}]),
    req("Apply twice (409)", "POST", "apply", "Only one application per job per candidate.", [STATUS(409), ERR()], token="candidateToken", formdata=[
        {"key": "job_id", "value": "{{jobId}}", "type": "text"}, {"key": "resume", "type": "file", "src": "sample-resume.pdf"}], ensure=["applicationId"]),
    req("Apply - cover note too long (400)", "POST", "apply", "Cover notes are limited to 5000 characters.", [STATUS(400), ERR()], token="candidateToken", formdata=[
        {"key": "job_id", "value": "{{jobId}}", "type": "text"}, {"key": "message", "value": "{{longText}}", "type": "text"},
        {"key": "resume", "type": "file", "src": "sample-resume.pdf"}], pre=['pm.variables.set("longText", "x".repeat(6000));']),
    req("Apply - employer is forbidden (403)", "POST", "apply", "Only candidates can apply.", [STATUS(403), ERR()], token="employerToken", formdata=[
        {"key": "job_id", "value": "{{jobId}}", "type": "text"}, {"key": "resume", "type": "file", "src": "sample-resume.pdf"}]),
    req("My applications (candidate)", "GET", "apply", "Candidate view of their own applications.", [
        STATUS(200), JSON_OK,
        "const list = pm.response.json();",
        'pm.test("Contains the application we just created", () => pm.expect(list.map(a => a.id)).to.include(pm.environment.get("applicationId")));',
        'pm.test("Starts as pending", () => pm.expect(list.find(a => a.id == pm.environment.get("applicationId")).status).to.eql("pending"));',
    ], token="candidateToken"),
    req("Applicants (employer)", "GET", "apply", "Employer sees applications to *their* jobs. Filters: `status`, `job` (id or title), `user`.", [
        STATUS(200), JSON_OK,
        'pm.test("Includes our applicant", () => pm.expect(pm.response.json().some(a => a.id == pm.environment.get("applicationId"))).to.be.true);',
        'pm.test("Includes contact data", () => pm.expect(pm.response.json()[0]).to.include.keys("user_name", "user_email", "job_title"));',
    ], token="employerToken", query=[("view", "applicants")]),
    req("Applicants - filter by status", "GET", "apply", "Combine filters freely.", [
        STATUS(200), 'pm.test("All results are pending", () => pm.response.json().forEach(a => pm.expect(a.status).to.eql("pending")));',
    ], token="employerToken", query=[("view", "applicants"), ("status", "pending")]),
    req("Applicants - candidate is forbidden (403)", "GET", "apply", "Candidates cannot list applicants.", [STATUS(403), ERR()],
        token="candidateToken", query=[("view", "applicants")]),
    req("Update application status", "POST", "apply", "JSON body `{application_id, status}`. Valid: pending, reviewed, shortlisted, accepted, rejected.", [
        STATUS(200)], token="employerToken", query=[("updateStatus", "1")], raw={"application_id": "{{applicationId}}", "status": "shortlisted"}),
    req("Update status - invalid value (400)", "POST", "apply", "", [STATUS(400), ERR()], token="employerToken",
        query=[("updateStatus", "1")], raw={"application_id": "{{applicationId}}", "status": "teleported"}),
    req("Update status - candidate is forbidden (403)", "POST", "apply", "Candidates cannot change statuses.", [STATUS(403), ERR()],
        token="candidateToken", query=[("updateStatus", "1")], raw={"application_id": "{{applicationId}}", "status": "accepted"}),
    req("Daily statistics (last 7 days)", "GET", "apply", "Application counts per day, zero-filled, for charts.", [
        STATUS(200), JSON_OK,
        "const s = pm.response.json();",
        'pm.test("Returns exactly 7 days", () => pm.expect(s).to.have.length(7));',
        'pm.test("Counts today\'s application", () => pm.expect(s[s.length - 1].total).to.be.at.least(1));',
    ], token="employerToken", query=[("days", "7")]),
    req("Download resume (employer)", "GET", "apply", "Streams the file. Only the applicant, the job owner or an admin may download.", [
        STATUS(200),
        'pm.test("Is a PDF", () => pm.expect(pm.response.headers.get("Content-Type")).to.include("application/pdf"));',
    ], token="employerToken", query=[("resume", "{{applicationId}}"), ("download", "1")]),
    req("Download resume - token in URL is ignored (401)", "GET", "apply", "Tokens are accepted only in the `Authorization` header, never in the URL (URLs end up in logs).", [STATUS(401)],
        auth="none", query=[("resume", "{{applicationId}}"), ("access_token", "{{employerToken}}")]),
    req("Download resume - no token (401)", "GET", "apply", "Resumes are private: anonymous callers get 401 (and users unrelated to the application get 403).", [STATUS(401)],
        auth="none", query=[("resume", "{{applicationId}}")]),
    req("Delete application (candidate)", "DELETE", "apply", "Candidates can withdraw their own applications; employers can delete applications to their jobs.", [
        STATUS(200)], token="candidateToken", form=[("id", "{{applicationId}}")]),
])

users = folder("4. Users", "Profile endpoints. Users edit only themselves; admins can edit anyone.", [
    req("Get my profile", "GET", "users", "Without `id` returns the current user.", [
        STATUS(200), 'pm.test("Is the candidate", () => pm.expect(pm.response.json().id).to.eql(Number(pm.environment.get("candidateId"))));',
        'pm.test("No password hash leaked", () => pm.expect(pm.response.json()).to.not.have.property("password"));'], token="candidateToken"),
    req("Candidate cannot read other users (403)", "GET", "users", "", [STATUS(403)], token="candidateToken", query=[("id", "{{employerId}}")]),
    req("SQL injection attempt is harmless", "GET", "users", "Queries are prepared and `id` is cast to an integer.", [
        STATUS(200), 'pm.test("Still returns exactly one user", () => pm.expect(pm.response.json()).to.have.property("id"));'],
        token="employerToken", query=[("id", "{{employerId}}' OR '1'='1")]),
    req("Update my profile", "POST", "users", "Change name/username/email/company or set a new `password` (min 8 chars).", [
        STATUS(200), 'pm.test("Confirms update", () => pm.expect(pm.response.json().success).to.eql("User updated"));'],
        token="candidateToken", raw={"name": "Candidate Renamed {{runId}}"}),
    req("Update profile - duplicate email (409)", "POST", "users", "", [STATUS(409), ERR()], token="candidateToken",
        raw={"email": "employer_{{runId}}@example.com"}, ensure=["employerUser"]),
    req("Employer cannot read unrelated users (403)", "GET", "users", "Employers can look up only people who applied to their jobs.", [STATUS(403), ERR()],
        token="employerToken", query=[("id", "{{adminId}}")]),
    req("Update profile - username too long (400)", "POST", "users", "", [STATUS(400), ERR()], token="candidateToken",
        raw={"username": "{{longName}}"}, pre=['pm.variables.set("longName", "u".repeat(120));']),
    req("Change password (returns a fresh token)", "POST", "users", "A new password signs out every existing session of the user. When you change your own password the response includes a new `token`.", [
        STATUS(200),
        "const j = pm.response.json();",
        'pm.test("Returns a new token", () => pm.expect(j.token).to.match(/^[\\w-]+\\.[\\w-]+$/));',
        'pm.environment.set("candidateOldToken", pm.environment.get("candidateToken"));',
        'pm.environment.set("candidateToken", j.token);',
    ], token="candidateToken", raw={"password": "Passw0rd!changed"}),
    req("Old token is rejected after password change (401)", "GET", "users", "", [STATUS(401)], token="candidateOldToken"),
    req("New token works", "GET", "users", "", [
        STATUS(200), 'pm.test("Is the candidate", () => pm.expect(pm.response.json().id).to.eql(Number(pm.environment.get("candidateId"))));'],
        token="candidateToken"),
    req("Users without token (401)", "GET", "users", "", [STATUS(401)], auth="none"),
])

admin = folder("5. Admin", "Admin-only endpoints. Everyone else gets 403.", [
    req("List users (admin)", "GET", "admin", "", [
        STATUS(200), 'pm.test("Contains our users", () => { const ids = pm.response.json().map(u => u.id); pm.expect(ids).to.include.members([Number(pm.environment.get("employerId")), Number(pm.environment.get("candidateId"))]); });',
        'pm.test("No password hashes", () => pm.response.json().forEach(u => pm.expect(u).to.not.have.property("password")));'], token="adminToken"),
    req("List users - employer is forbidden (403)", "GET", "admin", "", [STATUS(403), ERR()], token="employerToken"),
    req("Change role (admin)", "POST", "admin", "Promote/demote a user. Admins cannot remove their own admin role.", [STATUS(200)], token="adminToken",
        raw={"id": "{{candidateId}}", "role": "employer"}),
    req("Change role back", "POST", "admin", "", [STATUS(200)], token="adminToken", raw={"id": "{{candidateId}}", "role": "candidate"}),
    req("Change role - invalid (400)", "POST", "admin", "", [STATUS(400), ERR()], token="adminToken", raw={"id": "{{candidateId}}", "role": "god"}),
    req("Admin cannot demote self (400)", "POST", "admin", "", [STATUS(400), ERR()], token="adminToken", raw={"id": "{{adminId}}", "role": "candidate"}),
    req("Delete unknown user (404)", "DELETE", "admin", "", [STATUS(404), ERR()], token="adminToken", form=[("id", "999999999")]),
])

cleanup = folder("6. Cleanup", "Removes the data created by this run.", [
    req("Delete test candidate (admin)", "DELETE", "admin", "Cascades to the user's applications.", [STATUS(200)], token="adminToken", form=[("id", "{{candidateId}}")]),
    req("Delete test employer (admin)", "DELETE", "admin", "Cascades to the employer's jobs.", [STATUS(200)], token="adminToken", form=[("id", "{{employerId}}")]),
])

DESCRIPTION = """# Hapible API

Job board API: employers post jobs, candidates apply with a resume, admins manage users.

## Quick start
1. Import this collection **and** an environment (`Local` or `Production`) and select it.
2. Make sure the API is running (`php -S localhost:8080 router.php`) and `adminPass` matches your admin password.
3. Run the collection (Runner / `newman`). Folders run in order and are self-contained: **1. Setup & Auth** creates unique users, **6. Cleanup** deletes them.

## Authentication
`POST /auth` returns a signed bearer token (valid 7 days). Every protected request here uses *Bearer* auth with the matching environment variable: `adminToken`, `employerToken`, `candidateToken`.

## Conventions
* Bodies may be JSON or form-encoded. Errors are always `{ "error": "..." }`.
* 400 validation · 401 missing/expired token · 403 wrong role/ownership · 404 not found · 409 conflict · 429 too many failed sign-ins.
* Scripts: the collection pre-request script generates a unique `runId`; each request has tests asserting status, schema and security rules (no password leaks, ownership checks, SQL injection safety).

## Newman
```
npx newman run Hapible.postman_collection.json -e Hapible.local.postman_environment.json --working-dir .
```
Full reference: `api-docs/Hapible_API_OpenAPI3.yaml`.
"""

collection = {
    "info": {"_postman_id": str(uuid.uuid5(uuid.NAMESPACE_URL, "hapible")), "name": "Hapible API", "description": DESCRIPTION,
             "schema": "https://schema.getpostman.com/json/collection/v2.1.0/collection.json"},
    "item": [setup, jobs, apps, users, admin, cleanup],
    "event": [
        {"listen": "prerequest", "script": js(
            "// Unique id per collection run so usernames/emails never collide.",
            'if (!pm.collectionVariables.get("runId")) {',
            '  pm.collectionVariables.set("runId", Date.now().toString(36) + Math.random().toString(36).slice(2, 6));',
            "}",
            'if (!pm.environment.get("baseUrl")) { throw new Error("Select a Hapible environment (baseUrl is not set)."); }',
        )},
        {"listen": "test", "script": js(
            "// Applies to every request.",
            'pm.test("Response time < 3s", () => pm.expect(pm.response.responseTime).to.be.below(3000));',
            'pm.test("No stack traces or SQL errors leaked", () => {',
            "  const t = pm.response.text();",
            '  pm.expect(t).to.not.match(/Fatal error|Stack trace|mysqli_sql_exception|You have an error in your SQL/i);',
            "});",
        )},
    ],
    "variable": [{"key": "runId", "value": ""}, {"key": "failCount", "value": "0"}, {"key": "failRun", "value": ""}],
}

def env(name, base, adminpass):
    vals = [("baseUrl", base, "default"), ("adminUser", "admin", "default"), ("adminPass", adminpass, "secret"),
            ("userPassword", "Passw0rd!test", "secret")]
    for v in ["adminToken", "employerToken", "candidateToken", "candidateOldToken"]: vals.append((v, "", "secret"))
    for v in ["adminId", "employerId", "candidateId", "jobId", "tempJobId", "applicationId", "employerUser", "candidateUser"]: vals.append((v, "", "default"))
    return {"id": str(uuid.uuid5(uuid.NAMESPACE_URL, name)), "name": name,
            "values": [{"key": k, "value": v, "type": t, "enabled": True} for k, v, t in vals],
            "_postman_variable_scope": "environment"}

(OUT / "Hapible.postman_collection.json").write_text(json.dumps(collection, indent=2))
(OUT / "Hapible.local.postman_environment.json").write_text(json.dumps(env("Hapible - Local", "http://localhost:8080/api", "ChangeMe!123"), indent=2))
(OUT / "Hapible.production.postman_environment.json").write_text(json.dumps(env("Hapible - Production", "https://your-domain.example/hapible/api", "CHANGE_ME"), indent=2))
print("ok")
