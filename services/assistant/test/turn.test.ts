import assert from "node:assert/strict";
import { createServer, type IncomingMessage, type ServerResponse } from "node:http";
import type { AddressInfo } from "node:net";
import { after, before, beforeEach, test } from "node:test";

type Recorded = { url: string; method: string; headers: IncomingMessage["headers"]; body: any };
let requests: Recorded[] = [];
let modelSteps: object[][] = [];
let tokenIsValid = true;
let toolResult: object = {};

/** Plays the backend and the model server. */
const fake = createServer(async (request: IncomingMessage, response: ServerResponse) => {
  let raw = "";
  for await (const part of request) raw += part;
  const url = request.url ?? "";
  requests.push({ url, method: request.method ?? "", headers: request.headers, body: raw ? JSON.parse(raw) : null });

  if (url === "/v1/chat/completions") {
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
      }),
    );
  } else {
    response.end(JSON.stringify(url.includes("/tools/") ? toolResult : { ok: true }));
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
const finished = () => requests.find((request) => request.url.endsWith("/finish"))?.body;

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

test("a confirmation card goes to the dashboard and not to the model", async () => {
  toolResult = { message: "لم ينفذ شيء بعد", card: { id: "card-1", title: "إضافة موظف" } };
  modelSteps = [callTool("c1"), [{ choices: [{ index: 0, delta: { content: "راجع الكارت" } }] }]];

  const events = await ask();

  assert.deepEqual(events[1], { type: "card", card: { id: "card-1", title: "إضافة موظف" } });
  assert.ok(!JSON.stringify(requests.filter((request) => request.url === "/v1/chat/completions")).includes("card-1"));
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
