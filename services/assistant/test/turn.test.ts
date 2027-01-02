import assert from "node:assert/strict";
import { createServer, type IncomingMessage, type ServerResponse } from "node:http";
import type { AddressInfo } from "node:net";
import { after, before, beforeEach, test } from "node:test";

type Recorded = { url: string; method: string; headers: IncomingMessage["headers"]; body: any };
let requests: Recorded[] = [];
let modelSteps: object[][] = [];
let tokenIsValid = true;
let toolResult: object = {};
let insist: string | null = null;
let saves = false;
let nothing_done: string | null = null;
let facts: object | null = null;
let not_found: string | undefined;
let understand: object | null = null;
let understood: object[] = [];
let files: { id: string; name: string; kind: string; content: string | Buffer }[] | null = null;
let asks: object[] = [];
let readAs: string[] = [];
let answers: { content: string; finish_reason: string }[] = [];

/** Plays the backend and the model server. */
const fake = createServer(async (request: IncomingMessage, response: ServerResponse) => {
  let raw = "";
  for await (const part of request) raw += part;
  const url = request.url ?? "";
  requests.push({ url, method: request.method ?? "", headers: request.headers, body: raw ? JSON.parse(raw) : null });

  if (url === "/apply-template") return void response.end(JSON.stringify({ prompt: "الكل" }));
  if (url === "/completion") {
    return void response.end(JSON.stringify({ content: readAs.shift(), stop_type: "eos", timings: { cache_n: 9, prompt_n: 1, prompt_ms: 1, predicted_n: 5 } }));
  }
  if (url === "/v1/chat/completions") {
    if (requests.at(-1)!.body.response_format) {
      const { content, finish_reason } = answers.shift()!;
      return void response.end(JSON.stringify({ choices: [{ message: { content }, finish_reason }], usage: { prompt_tokens: 10, completion_tokens: 5 } }));
    }
    if (!requests.at(-1)!.body.stream) return void response.end(JSON.stringify({ timings: { cache_n: 0, prompt_n: 1, prompt_ms: 1 } }));
    const events = modelSteps.shift() ?? [];
    const text = events.map((event) => `data: ${JSON.stringify(event)}\n\n`).join("") + "data: [DONE]\n\n";
    // Cut in odd places: Arabic letters and lines must survive it.
    const bytes = Buffer.from(text);
    for (let i = 0; i < bytes.length; i += 7) response.write(bytes.subarray(i, i + 7));
    response.end();
    return;
  }
  if (url === "/api/v1/assistant/prompt") {
    response.writeHead(200, { "Content-Type": "application/json" });
    response.end(JSON.stringify({ provider: "local", system: "قواعد", tools: [] }));
    return;
  }
  if (!tokenIsValid) return void response.writeHead(401).end();
  response.setHeader("Content-Type", "application/json");
  if (url === "/api/v1/assistant/turn") {
    response.end(
      JSON.stringify({
        provider: "local",
        max_steps: 3,
        system: "قواعد",
        tools: [{ name: "get_attendance", description: "حضور", parameters: { type: "object", properties: {} } }],
        messages: [{ role: "user", content: "مين غايب؟" }],
        insist,
        saves,
        nothing_done,
        facts,
        not_found,
        understand,
        files: files?.map(({ content: _, ...file }) => file) ?? null,
      }),
    );
  } else if (url.startsWith("/api/v1/assistant/turn/files/") && request.method === "GET") {
    response.end(files!.find((file) => url.endsWith(`/${file.id}`))!.content);
  } else if (url.endsWith("/understood")) {
    response.end(JSON.stringify({ requests: understood }));
  } else if (url.endsWith("/files/read")) {
    response.end(JSON.stringify({ asks }));
  } else {
    response.end(JSON.stringify(url.includes("/tools/") || url.endsWith("/files/fill") ? toolResult : { ok: true }));
  }
});

let base = "";
let close = () => {};
before(async () => {
  await new Promise<void>((resolve) => fake.listen(0, "127.0.0.1", resolve));
  const fakeUrl = `http://127.0.0.1:${(fake.address() as AddressInfo).port}`;
  Object.assign(process.env, { PORT: "0", WARM_EVERY_MS: "3600000", BACKEND_URL: fakeUrl, LOCAL_MODEL_URL: fakeUrl, ASSISTANT_SERVICE_SECRET: "s" });
  const { server } = await import("../src/main.ts");
  if (!server.listening) await new Promise((resolve) => server.once("listening", resolve));
  while (!requests.some((request) => request.url === "/v1/chat/completions")) await new Promise((resolve) => setTimeout(resolve, 5));
  base = `http://127.0.0.1:${(server.address() as AddressInfo).port}`;
  close = () => {
    for (const running of [server, fake]) {
      running.close();
      running.closeAllConnections();
    }
  };
});
after(() => close());
beforeEach(() => {
  requests = [];
  modelSteps = [];
  tokenIsValid = true;
  insist = null;
  saves = false;
  nothing_done = null;
  facts = null;
  not_found = undefined;
  understand = null;
  toolResult = { total: 1, rows: [{ name: "ليلى" }] };
});

const say = (content: string) => ({ choices: [{ delta: { content } }] });
const usage = { choices: [], usage: { prompt_tokens: 10, completion_tokens: 5 } };
const callTool = (id: string) => [
  { choices: [{ delta: { tool_calls: [{ index: 0, id, function: { name: "get_attendance", arguments: '{"day":' } }] } }] },
  { choices: [{ delta: { tool_calls: [{ index: 0, function: { arguments: '"today"}' } }] } }] },
  usage,
];

async function ask(token = "t"): Promise<{ type: string; [key: string]: unknown }[]> {
  const response = await fetch(`${base}/assistant-stream`, { method: "POST", headers: { "X-Assistant-Turn": token } });
  assert.equal(response.status, 200);
  const text = await response.text();
  return [...text.matchAll(/^data: (.*)$/gm)].map((match) => JSON.parse(match[1]!));
}
const finished = () => requests.findLast((request) => request.url.endsWith("/finish"))?.body;

test("runs a tool through the backend and streams the answer", async () => {
  modelSteps = [callTool("c1"), [say("ليلى "), say("غايبة"), usage]];

  const events = await ask("turn-token");

  assert.deepEqual(events.map((event) => event.type), ["tool", "text", "text", "done"]);
  const tool = requests.find((request) => request.url.endsWith("/tools/get_attendance"))!;
  assert.deepEqual(tool.body, { arguments: { day: "today" } });
  assert.equal(tool.headers["x-assistant-turn"], "turn-token");
  assert.equal(tool.headers["x-assistant-secret"], "s");
  const second = requests.filter((request) => request.url === "/v1/chat/completions")[1]!;
  assert.deepEqual(second.body.messages.at(-1), { role: "tool", tool_call_id: "c1", content: '{"total":1,"rows":[{"name":"ليلى"}]}' });
  assert.deepEqual(finished(), { status: "done", text: "ليلى غايبة", model: "local", input_tokens: 20, output_tokens: 10, cost_usd: 0 });
});

test("an answer written by the backend goes out without asking the model again", async () => {
  toolResult = { total: 1, rows: [{ name: "ليلى" }], answer: "الغائبون: 1\nليلى" };
  modelSteps = [callTool("c1")];

  const events = await ask();

  assert.deepEqual(events, [{ type: "tool", name: "get_attendance" }, { type: "text", delta: "الغائبون: 1\nليلى" }, { type: "done" }]);
  assert.equal(requests.filter((request) => request.url === "/v1/chat/completions").length, 1);
  assert.equal(finished().text, "الغائبون: 1\nليلى");
});

test("a model that says it can't is told once that it can, and nobody sees the refusal", async () => {
  insist = "تقدر";
  modelSteps = [[say("لا، أنا مش قادر "), say("أضيف مجلدات."), usage], [...callTool("c1")], [say("تم"), usage]];

  const events = await ask();

  assert.deepEqual(events.map((event) => event.type), ["tool", "text", "done"]);
  const second = requests.filter((request) => request.url === "/v1/chat/completions")[1]!;
  assert.deepEqual(second.body.messages.slice(1), [{ role: "user", content: "مين غايب؟\n(تقدر)" }]);
  assert.equal(finished().text, "تم");
});

test("a model that says it changed something without a tool is not believed", async () => {
  nothing_done = "لم يتغير شيء";
  for (const claim of ["غيرت صلاحيات ليلى وأصبحت أدمن.", "حسناً، تم إلغاء الحذف.", "I have updated the price.", "لقد حذفت العميل"]) {
    modelSteps = [[say(claim), usage]];
    assert.deepEqual((await ask())[0], { type: "text", delta: "لم يتغير شيء" }, claim);
  }
  for (const honest of ["لم أحذف أي شيء.", "تمام، أنا هنا.", "ما غيرت شيئاً.", "اكتب اسم العميل أولاً. بعدها لو ضغطت تأكيد تم الحذف."]) {
    modelSteps = [[say(honest), usage]];
    assert.deepEqual((await ask())[0], { type: "text", delta: honest }, honest);
  }
});

test("a fact that nobody wrote is looked up, and never shown", async () => {
  facts = { reminder: "ابحث", not_found: "لم أجد" };
  const madeUp = [say("العنوان: شارع الملك فهد، حي النرجس."), usage];
  modelSteps = [madeUp, callTool("c1"), [say("ليلى"), usage]];
  assert.deepEqual((await ask()).map((event) => event.type), ["tool", "text", "done"]);

  modelSteps = [madeUp, madeUp];
  assert.deepEqual((await ask())[0], { type: "text", delta: "لم أجد" });

  // Then it may do nothing but look it up.
  [modelSteps, readAs, toolResult] = [[madeUp], ["get_leaves>\n</function>"], { answer: "من السجل" }];
  await ask();
  assert.equal(finished().text, "من السجل");

  for (const honest of ["غايب اليوم.", "العنوان غير مسجل عندنا في السجل.", "تقصد عنوان محمود السيد؟"]) {
    modelSteps = [[say(honest), usage]];
    assert.deepEqual((await ask())[0], { type: "text", delta: honest });
  }
});

test("a number from nowhere or a call written as text is not shown", async () => {
  not_found = "لم أجد";
  for (const text of ["نسبة الالتزام: 100% ومفيش متأخرين", 'change_record {"action":"add"}']) {
    requests = [];
    modelSteps = [[say(text), usage]];
    await ask();
    assert.equal(finished().text, "لم أجد");
  }
});

test("the ids of kinds stay out of what the user reads", async () => {
  modelSteps = [[say("تقصد مقاول (project_contractor) أم مجلد؟"), usage]];
  assert.deepEqual((await ask())[0], { type: "text", delta: "تقصد مقاول أم مجلد؟" });
});

test("a new value is not done with looking the record up", async () => {
  [insist, saves] = ["احفظ", true];
  modelSteps = [callTool("c1"), [say("أنا عايز أعدل الرقم."), usage], [say("تم"), usage]];

  assert.deepEqual((await ask()).filter((event) => event.type === "text"), [{ type: "text", delta: "تم" }]);
  const third = requests.filter((request) => request.url === "/v1/chat/completions")[2]!;
  assert.deepEqual(third.body.messages.slice(1), [{ role: "user", content: "مين غايب؟\n(احفظ)" }]);
});

test("a question back to a request for a change to a request for a change goes out as it is", async () => {
  insist = "تقدر";
  modelSteps = [[say("أي "), say("عميل؟"), usage]];

  assert.deepEqual((await ask()).slice(0, 1), [{ type: "text", delta: "أي عميل؟" }]);
  assert.equal(finished().text, "أي عميل؟");
});

const about = (when: string, looks = false) => ({ when, looks, user: "«...»\n[افهم]", grammar: "root ::= .", max_tokens: 300 });
const request = (ask: string, act: string) => ({ asked: { do: act, ask }, message: `المطلوب ${ask}`, insist: null, nothing_done: null, facts: null });

const wrote = (act: string, ...given: [string, string][]) => `employee\n</parameter>\n${given.map(([name, value]) => `<parameter=${name}>\n${value}\n</parameter>\n`).join("")}</function>\n</tool_call>`;
const looked = "get_attendance>\n<parameter=day>\ntoday\n</parameter>\n</function>";

test("a message with two requests gets two answers, each to one of them", async () => {
  understand = about("first");
  readAs = ["show: أ\nedit: ب", looked, wrote("edit", ["name", "ليلى"], ["values", '{"branch": "جدة"}'])];
  understood = [request("أ", "show"), request("ب", "edit")];
  toolResult = { answer: "تمام" };

  await ask();

  assert.equal(finished().text, "تمام\n\nتمام");
  const called = requests.filter((one) => one.url.includes("/tools/")).map((one) => [one.url.split("/").at(-1), one.body]);
  assert.deepEqual(called, [
    ["get_attendance", { arguments: { day: "today" }, asked: { do: "show", ask: "أ", is_first: false } }],
    ["change_record", { arguments: { action: "edit", type: "employee", name: "ليلى", values: { branch: "جدة" } }, asked: { do: "edit", ask: "ب", is_first: false } }],
  ]);
  assert.equal(requests.find((one) => one.url.endsWith("/understood"))!.body.answer, "show: أ\nedit: ب");
  const questions = requests.filter((one) => one.url === "/apply-template").map((one) => one.body.messages.at(-1).content);
  assert.deepEqual(questions, ["«...»\n[افهم]", "المطلوب أ", "المطلوب ب"]);
  // What is known of the request is written for the model.
  const starts = requests.filter((one) => one.url === "/completion").map((one) => one.body.prompt);
  assert.deepEqual(starts, ["الكل", "الكل<tool_call>\n<function=", "الكل<tool_call>\n<function=change_record>\n<parameter=action>\nedit\n</parameter>\n<parameter=type>\n"]);
});

test("a message that the model does nothing with is looked at again", async () => {
  understand = about("unsure");
  readAs = ["edit: ب", wrote("edit")];
  understood = [request("ب", "edit")];
  toolResult = { answer: "راجع" };
  modelSteps = [[say("عايز إيه؟"), usage]];

  await ask();
  assert.equal(finished().text, "راجع");

  // Small talk stays small talk.
  readAs = ["none: هلا"];
  understood = [];
  requests = [];
  modelSteps = [[say("هلا بيك"), usage]];
  await ask();
  assert.equal(finished().text, "هلا بيك");
});

test("an answer that only lists the requests is done, and not shown", async () => {
  understand = about("unsure");
  readAs = ["none: ب", looked];
  understood = [request("ب", "show")];
  toolResult = { answer: "واحد" };
  modelSteps = [[say("show: ب"), usage]];

  await ask();
  assert.equal(finished().text, "واحد");
});

test("looking something up is right when that was asked for, and not when a change was", async () => {
  understand = about("unsure", true);
  toolResult = { answer: "موجود" };
  for (const [act, calls] of [["show", 1], ["edit", 1]] as const) {
    requests = [];
    readAs = [`${act}: ب`, wrote(act)];
    understood = [request("ب", act)];
    modelSteps = [callTool("c1")];
    await ask();
    const tools = requests.filter((one) => one.url.includes("/tools/"));
    assert.equal(tools.length, calls);
    assert.equal(tools[0]!.body.asked?.do, act === "show" ? undefined : "edit");
  }
});

test("what no tool changes is answered in words", async () => {
  understand = about("first");
  for (const answer of ["none", wrote("edit").slice(0, 20)]) {
    requests = [];
    readAs = ["edit: ب", answer];
    understood = [request("ب", "edit")];
    modelSteps = [[say("مش متاح من هنا."), usage]];

    await ask();

    assert.equal(finished().text, "مش متاح من هنا.");
    assert.equal(requests.some((one) => one.url.includes("/tools/")), false);
  }
});

test("a claim after a lookup is not believed either", async () => {
  nothing_done = "لم يتغير شيء";
  modelSteps = [callTool("c1"), [say("تم إضافة "), say("الرقم الجديد إلى ملف ليلى، وكل شيء محفوظ الآن في النظام كما طلبت."), usage]];

  await ask();

  assert.equal(finished().text, "لم يتغير شيء");
});

test("a confirmation card goes to the dashboard and not to the model", async () => {
  toolResult = { message: "لم ينفذ شيء بعد", card: { id: "card-1", title: "إضافة موظف" } };
  modelSteps = [callTool("c1"), [{ choices: [{ index: 0, delta: { content: "راجع الكارت" } }] }]];

  const events = await ask();

  assert.deepEqual(events[1], { type: "card", card: { id: "card-1", title: "إضافة موظف" } });
  assert.ok(!JSON.stringify(requests.filter((request) => request.url === "/v1/chat/completions")).includes("card-1"));
});

test("a call that the model closed too early keeps its values", async () => {
  const broken = { action: 'add\n</function>\n</tool_call>\n<parameter=forum_group>\n{"name": "الرياضة"}', type: "forum_group" };
  modelSteps = [[{ choices: [{ index: 0, delta: { tool_calls: [{ index: 0, id: "c1", function: { name: "get_attendance", arguments: JSON.stringify(broken) } }] } }] }], [say("تم"), usage]];

  await ask();

  const tool = requests.find((request) => request.url.endsWith("/tools/get_attendance"))!;
  assert.deepEqual(tool.body, { arguments: { action: "add", values: { name: "الرياضة" }, type: "forum_group" } });
});

test("files are read and asked about, and end in a card", async () => {
  files = [
    { id: "f1", name: "سيرة.txt", kind: "text", content: "الاسم\u200f: ليلى  حسن" },
    { id: "f2", name: "employees.xlsx", kind: "table", content: "" },
    { id: "f3", name: "broken.pdf", kind: "pdf", content: "not a pdf" },
  ];
  asks = [{ id: "document.0", system: "انسخ", user: "ليلى حسن", choose: { question: "ما فيه؟", schema: { type: "object" } }, question: "انقل", schema: { type: "object", properties: { personal: 1, salary: 2, course: 3 }, required: ["personal"] }, max_tokens: 20 }];
  answers = [{ content: '{"personal":false,"salary":false,"course":true}', finish_reason: "stop" }, { content: '{"personal":{"name":"ليلى حسن"},"course":[{"name":"أ"},{"name":"ب', finish_reason: "length" }];
  toolResult = { message: "لم ينفذ شيء بعد", card: { id: "card-1" }, answer: "راجع الكارت" };

  const events = await ask();
  files = null;

  assert.deepEqual(events, [
    { type: "tool", name: "read_files" },
    { type: "tool", name: "understand_files" },
    { type: "tool", name: "fill_profiles" },
    { type: "card", card: { id: "card-1" } },
    { type: "text", delta: "راجع الكارت" },
    { type: "done" },
  ]);
  const sent = (path: string) => requests.find((request) => request.url.endsWith(path))!;
  assert.deepEqual(sent("/files/read").body, { texts: { f1: "الاسم: ليلى  حسن", f3: "" } });
  assert.equal(requests.some((request) => request.url.endsWith("/files/f2")), false);
  const schemas = requests.filter((request) => request.url === "/v1/chat/completions").map((request) => request.body.response_format.json_schema.schema);
  assert.deepEqual(schemas, [{ type: "object" }, { type: "object", properties: { personal: 1, course: 3 }, required: ["personal", "course"] }]);
  const asked = requests.filter((request) => request.url === "/v1/chat/completions").map((request) => request.body.messages.map((message: any) => message.content));
  assert.deepEqual(asked[1].slice(0, 2), asked[0]);
  assert.deepEqual(asked[1].slice(1), ["ليلى حسن\n\nما فيه؟", '{"personal":false,"salary":false,"course":true}', "انقل"]);
  assert.deepEqual(sent("/files/fill").body, { answers: { "document.0": { personal: { name: "ليلى حسن" }, course: [{ name: "أ" }] } }, is_cut: true });
  assert.deepEqual(finished(), { status: "done", text: "راجع الكارت", model: "local", input_tokens: 20, output_tokens: 10, cost_usd: 0 });
});

test("stops a model that never answers", async () => {
  modelSteps = [callTool("1"), callTool("2"), callTool("3"), callTool("4")];

  assert.deepEqual((await ask()).at(-1), { type: "error", code: "failed" });
  assert.equal(finished().status, "failed");
  assert.equal(requests.filter((request) => request.url.includes("/tools/")).length, 3);
});

test("a refused turn never reaches the model", async () => {
  tokenIsValid = false;

  assert.deepEqual(await ask(), [{ type: "error", code: "expired" }]);
  assert.equal(requests.length, 1);
});

test("the model server is not open to the browser", async () => {
  assert.equal((await fetch(`${base}/v1/chat/completions`, { method: "POST" })).status, 404);
  assert.equal((await fetch(`${base}/assistant-stream`, { method: "POST" })).status, 400);
});
