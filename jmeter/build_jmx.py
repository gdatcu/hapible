#!/usr/bin/env python3
"""Generates jmeter/Hapible_Performance_Test.jmx  (JMeter 5.x)."""
import pathlib
from xml.sax.saxutils import escape, quoteattr

OUT = pathlib.Path(__file__).parent / "Hapible_Performance_Test.jmx"

def prop(kind, name, value): return f'<{kind} name="{name}">{escape(str(value))}</{kind}>'
def sprop(n, v): return prop("stringProp", n, v)
def bprop(n, v): return prop("boolProp", n, str(v).lower())

def tree(inner): return f"<hashTree>{inner}</hashTree>"

def user_vars(d):
    items = "".join(f'<elementProp name="{k}" elementType="Argument"><stringProp name="Argument.name">{k}</stringProp>'
                    f'<stringProp name="Argument.value">{escape(v)}</stringProp><stringProp name="Argument.metadata">=</stringProp></elementProp>'
                    for k, v in d.items())
    return (f'<Arguments guiclass="ArgumentsPanel" testclass="Arguments" testname="User Defined Variables" enabled="true">'
            f'<collectionProp name="Arguments.arguments">{items}</collectionProp></Arguments>') + tree("")

def http_defaults():
    return ('<ConfigTestElement guiclass="HttpDefaultsGui" testclass="ConfigTestElement" testname="HTTP Request Defaults" enabled="true">'
            '<elementProp name="HTTPsampler.Arguments" elementType="Arguments" guiclass="HTTPArgumentsPanel" testclass="Arguments" enabled="true"><collectionProp name="Arguments.arguments"/></elementProp>'
            + sprop("HTTPSampler.domain", "${HOST}") + sprop("HTTPSampler.port", "${PORT}") + sprop("HTTPSampler.protocol", "${PROTOCOL}")
            + sprop("HTTPSampler.connect_timeout", "5000") + sprop("HTTPSampler.response_timeout", "30000")
            + '</ConfigTestElement>') + tree("")

def headers(hs, name="HTTP Header Manager"):
    items = "".join(f'<elementProp name="" elementType="Header"><stringProp name="Header.name">{n}</stringProp><stringProp name="Header.value">{escape(v)}</stringProp></elementProp>' for n, v in hs.items())
    return (f'<HeaderManager guiclass="HeaderPanel" testclass="HeaderManager" testname="{name}" enabled="true"><collectionProp name="HeaderManager.headers">{items}</collectionProp></HeaderManager>') + tree("")

def json_assert(path, expected=None, name=None):
    name = name or f"JSON {path}"
    return (f'<JSONPathAssertion guiclass="JSONPathAssertionGui" testclass="JSONPathAssertion" testname="{escape(name)}" enabled="true">'
            + sprop("JSON_PATH", path) + sprop("EXPECTED_VALUE", expected or "") + bprop("JSONVALIDATION", expected is not None)
            + bprop("EXPECT_NULL", False) + bprop("INVERT", False) + bprop("ISREGEX", False) + '</JSONPathAssertion>') + tree("")

def code_assert(code):
    return ('<ResponseAssertion guiclass="AssertionGui" testclass="ResponseAssertion" testname="Status is %s" enabled="true">'
            '<collectionProp name="Asserion.test_strings"><stringProp name="1">%s</stringProp></collectionProp>'
            '<stringProp name="Assertion.custom_message"></stringProp><stringProp name="Assertion.test_field">Assertion.response_code</stringProp>'
            '<boolProp name="Assertion.assume_success">false</boolProp><intProp name="Assertion.test_type">8</intProp></ResponseAssertion>' % (code, code)) + tree("")

def json_extract(var, path, default="NOT_FOUND"):
    return (f'<JSONPostProcessor guiclass="JSONPostProcessorGui" testclass="JSONPostProcessor" testname="Extract {var}" enabled="true">'
            + sprop("JSONPostProcessor.referenceNames", var) + sprop("JSONPostProcessor.jsonPathExprs", path)
            + sprop("JSONPostProcessor.match_numbers", "1") + sprop("JSONPostProcessor.defaultValues", default) + '</JSONPostProcessor>') + tree("")

def groovy(script, name="JSR223", kind="PostProcessor"):
    return (f'<JSR223{kind} guiclass="TestBeanGUI" testclass="JSR223{kind}" testname="{escape(name)}" enabled="true">'
            + sprop("scriptLanguage", "groovy") + sprop("cacheKey", "true") + sprop("script", script) + f'</JSR223{kind}>') + tree("")

def timer(lo=500, rng=1000):
    return ('<UniformRandomTimer guiclass="UniformRandomTimerGui" testclass="UniformRandomTimer" testname="Think time" enabled="true">'
            + sprop("ConstantTimer.delay", str(lo)) + sprop("RandomTimer.range", str(rng)) + '</UniformRandomTimer>') + tree("")

def sampler(name, method, path, *, body=None, query=None, files=None, form=None, children=""):
    args = ""
    if body is not None:
        args = ('<elementProp name="HTTPsampler.Arguments" elementType="Arguments"><collectionProp name="Arguments.arguments">'
                '<elementProp name="" elementType="HTTPArgument"><boolProp name="HTTPArgument.always_encode">false</boolProp>'
                f'<stringProp name="Argument.value">{escape(body)}</stringProp><stringProp name="Argument.metadata">=</stringProp></elementProp></collectionProp></elementProp>')
    elif form or query:
        items = "".join(f'<elementProp name="{k}" elementType="HTTPArgument"><boolProp name="HTTPArgument.always_encode">true</boolProp>'
                        f'<stringProp name="Argument.value">{escape(v)}</stringProp><stringProp name="Argument.metadata">=</stringProp>'
                        f'<boolProp name="HTTPArgument.use_equals">true</boolProp><stringProp name="Argument.name">{k}</stringProp></elementProp>'
                        for k, v in (form or query))
        args = f'<elementProp name="HTTPsampler.Arguments" elementType="Arguments"><collectionProp name="Arguments.arguments">{items}</collectionProp></elementProp>'
    else:
        args = '<elementProp name="HTTPsampler.Arguments" elementType="Arguments"><collectionProp name="Arguments.arguments"/></elementProp>'
    file_xml = ""
    if files:
        fi = "".join(f'<elementProp name="${{{p}}}" elementType="HTTPFileArg"><stringProp name="File.path">${{{p}}}</stringProp><stringProp name="File.paramname">{n}</stringProp><stringProp name="File.mimetype">{m}</stringProp></elementProp>' for n, p, m in files)
        file_xml = f'<elementProp name="HTTPsampler.Files" elementType="HTTPFileArgs"><collectionProp name="HTTPFileArgs.files">{fi}</collectionProp></elementProp>'
    s = (f'<HTTPSamplerProxy guiclass="HttpTestSampleGui" testclass="HTTPSamplerProxy" testname="{escape(name)}" enabled="true">'
         + args + file_xml + sprop("HTTPSampler.path", "${BASE_PATH}/" + path) + sprop("HTTPSampler.method", method)
         + bprop("HTTPSampler.follow_redirects", True) + bprop("HTTPSampler.use_keepalive", True)
         + bprop("HTTPSampler.postBodyRaw", body is not None) + bprop("HTTPSampler.DO_MULTIPART_POST", bool(files))
         + '</HTTPSamplerProxy>')
    return s + tree(children)

JSON_H = {"Content-Type": "application/json", "Accept": "application/json"}
AUTH = lambda var: headers({"Authorization": "Bearer ${%s}" % var, "Accept": "application/json"}, "Bearer auth")

def thread_group(name, threads, ramp, loops_or_duration, children, *, kind="ThreadGroup", enabled=True):
    dur = loops_or_duration == "duration"
    g = (f'<{kind} guiclass="ThreadGroupGui" testclass="{kind}" testname="{escape(name)}" enabled="{str(enabled).lower()}">'
         + sprop("ThreadGroup.on_sample_error", "continue")
         + '<elementProp name="ThreadGroup.main_controller" elementType="LoopController" guiclass="LoopControlPanel" testclass="LoopController" enabled="true">'
         + bprop("LoopController.continue_forever", False) + sprop("LoopController.loops", "-1" if dur else str(loops_or_duration)) + '</elementProp>'
         + sprop("ThreadGroup.num_threads", threads) + sprop("ThreadGroup.ramp_time", ramp)
         + bprop("ThreadGroup.scheduler", dur) + sprop("ThreadGroup.duration", "${DURATION}" if dur else "") + sprop("ThreadGroup.delay", "")
         + bprop("ThreadGroup.same_user_on_next_iteration", True) + f'</{kind}>')
    return g + tree(children)

# ----------------------------------------------------------------- scenarios
setup = thread_group("setUp - create employer & job", 1, 1, 1, "".join([
    sampler("Register employer", "POST", "register", body='{"name":"Perf Employer","username":"${employerUser}","email":"${employerUser}@example.com","password":"PerfTest123!","role":"employer","company_name":"PerfCo"}',
            children=groovy('vars.put("employerUser", "perf_emp_" + System.currentTimeMillis())', "Unique employer name", "PreProcessor") + headers(JSON_H) + code_assert(201) + json_extract("employerId", "$.id") +
            groovy('props.put("employerId", vars.get("employerId"))', "Share employer id")),
    sampler("Login employer", "POST", "auth", body='{"username":"${employerUser}","password":"PerfTest123!"}',
            children=headers(JSON_H) + code_assert(200) + json_extract("employerToken", "$.token") +
            groovy('props.put("employerToken", vars.get("employerToken"))', "Share token with all threads")),
    sampler("Create job for load test", "POST", "jobs", body='{"title":"Performance Job","description":"Created by JMeter","expires_at":"2099-01-01"}',
            children=headers({**JSON_H, "Authorization": "Bearer ${employerToken}"}) + code_assert(201) + json_extract("jobId", "$.id") +
            groovy('props.put("jobId", vars.get("jobId"))', "Share job id")),
]), kind="SetupThreadGroup")

browse = thread_group("Anonymous visitors - browse jobs", "${BROWSE_USERS}", "${RAMP_UP}", "duration", "".join([
    sampler("GET /jobs", "GET", "jobs", children=headers({"Accept": "application/json"}) + code_assert(200) + json_assert("$[0].id", None, "Jobs list not empty")),
    timer(300, 700),
    sampler("GET /jobs (refresh)", "GET", "jobs", children=headers({"Accept": "application/json"}) + code_assert(200)),
    timer(500, 1500),
]))

CAND_PWD = "PerfTest123!"
candidate = thread_group("Candidates - register, login, browse, apply", "${CANDIDATE_USERS}", "${RAMP_UP}", "duration", "".join([
    sampler("Register candidate", "POST", "register", body='{"name":"Perf Candidate","username":"${cUser}","email":"${cUser}@example.com","password":"%s","role":"candidate"}' % CAND_PWD,
            children=groovy('''vars.put("cUser", "perf_c_" + UUID.randomUUID().toString().replace("-", "").take(16))
vars.put("jobId", props.get("jobId"))''', "Unique user per iteration", "PreProcessor") + headers(JSON_H) + code_assert(201)),
    timer(200, 400),
    sampler("Login candidate", "POST", "auth", body='{"username":"${cUser}","password":"%s"}' % CAND_PWD,
            children=headers(JSON_H) + code_assert(200) + json_extract("token", "$.token") + json_assert("$.user.role", "candidate", "Role is candidate")),
    sampler("Browse jobs", "GET", "jobs", children=AUTH("token") + code_assert(200)),
    timer(500, 1000),
    sampler("My profile", "GET", "users", children=AUTH("token") + code_assert(200) + json_assert("$.username", None, "Has username")),
    sampler("Apply with resume", "POST", "apply", form=[("job_id", "${jobId}"), ("message", "Performance test application")],
            files=[("resume", "RESUME_PATH", "application/pdf")],
            children=AUTH("token") + code_assert(201) + json_extract("applicationId", "$.id")),
    timer(300, 700),
    sampler("My applications", "GET", "apply", children=AUTH("token") + code_assert(200) + json_assert("$[0].status", "pending", "Application is pending")),
]))

employer = thread_group("Employers - review applicants", "${EMPLOYER_USERS}", "${RAMP_UP}", "duration", "".join([
    groovy('vars.put("token", props.get("employerToken"))', "Use shared employer token", "PreProcessor"),
    sampler("Applicants", "GET", "apply", query=[("view", "applicants")], children=AUTH("token") + code_assert(200)),
    timer(500, 1500),
    sampler("Applicants - filter pending", "GET", "apply", query=[("view", "applicants"), ("status", "pending")], children=AUTH("token") + code_assert(200)),
    sampler("Daily statistics", "GET", "apply", query=[("days", "30")], children=AUTH("token") + code_assert(200) + json_assert("$[29].date", None, "30 data points")),
    timer(800, 2000),
]))

teardown = thread_group("tearDown - remove test data", 1, 1, 1, "".join([
    sampler("Admin login", "POST", "auth", body='{"username":"${ADMIN_USER}","password":"${ADMIN_PASS}"}',
            children=headers(JSON_H) + code_assert(200) + json_extract("adminToken", "$.token")),
    sampler("Delete perf employer (cascades jobs & applications)", "DELETE", "admin", form=[("id", "${__P(employerId)}")],
            children=headers({"Authorization": "Bearer ${adminToken}", "Content-Type": "application/x-www-form-urlencoded"}) + code_assert(200)),
]), kind="PostThreadGroup")

# Resume path variable: user variable set from property so it can be overridden with -JRESUME=...
variables = {
    "PROTOCOL": "${__P(protocol,http)}", "HOST": "${__P(host,localhost)}", "PORT": "${__P(port,8080)}", "BASE_PATH": "${__P(basePath,/api)}",
    "BROWSE_USERS": "${__P(browseUsers,20)}", "CANDIDATE_USERS": "${__P(candidateUsers,10)}", "EMPLOYER_USERS": "${__P(employerUsers,3)}",
    "RAMP_UP": "${__P(rampUp,30)}", "DURATION": "${__P(duration,120)}",
    "ADMIN_USER": "${__P(adminUser,admin)}", "ADMIN_PASS": "${__P(adminPass,ChangeMe!123)}",
    "RESUME_PATH": "${__P(resume,sample-resume.pdf)}",
}

summary = ('<ResultCollector guiclass="SummaryReport" testclass="ResultCollector" testname="Summary Report" enabled="true"><boolProp name="ResultCollector.error_logging">false</boolProp>'
           '<objProp><name>saveConfig</name><value class="SampleSaveConfiguration"><time>true</time><latency>true</latency><timestamp>true</timestamp><success>true</success><label>true</label><code>true</code><message>true</message><threadName>true</threadName><dataType>true</dataType><encoding>false</encoding><assertions>true</assertions><subresults>true</subresults><responseData>false</responseData><samplerData>false</samplerData><xml>false</xml><fieldNames>true</fieldNames><responseHeaders>false</responseHeaders><requestHeaders>false</requestHeaders><responseDataOnError>false</responseDataOnError><saveAssertionResultsFailureMessage>true</saveAssertionResultsFailureMessage><assertionsResultsToSave>0</assertionsResultsToSave><bytes>true</bytes><sentBytes>true</sentBytes><url>true</url><threadCounts>true</threadCounts><idleTime>true</idleTime><connectTime>true</connectTime></value></objProp>'
           '<stringProp name="filename"></stringProp></ResultCollector>') + tree("")
tree_listener = summary.replace("SummaryReport", "ViewResultsFullVisualizer").replace("Summary Report", "View Results Tree (disable for load runs)").replace('enabled="true"', 'enabled="false"')

plan = ('<?xml version="1.0" encoding="UTF-8"?><jmeterTestPlan version="1.2" properties="5.0" jmeter="5.6.3"><hashTree>'
        '<TestPlan guiclass="TestPlanGui" testclass="TestPlan" testname="Hapible Performance Test" enabled="true">'
        '<stringProp name="TestPlan.comments">Load test for the Hapible API. Override any setting with -J properties, see jmeter/README.md.</stringProp>'
        '<boolProp name="TestPlan.functional_mode">false</boolProp><boolProp name="TestPlan.serialize_threadgroups">false</boolProp>'
        '<elementProp name="TestPlan.user_defined_variables" elementType="Arguments" guiclass="ArgumentsPanel" testclass="Arguments" testname="User Defined Variables" enabled="true"><collectionProp name="Arguments.arguments"/></elementProp>'
        '</TestPlan><hashTree>'
        + user_vars(variables) + http_defaults()
        + headers({"User-Agent": "Hapible-JMeter"}, "Common headers")
        + setup + browse + candidate + employer + teardown + summary + tree_listener
        + '</hashTree></hashTree></jmeterTestPlan>')
OUT.write_text(plan)
print("written", OUT)
