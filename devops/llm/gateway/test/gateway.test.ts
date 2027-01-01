import assert from "node:assert/strict";
import { createHash } from "node:crypto";
import { createServer, type IncomingMessage, type ServerResponse } from "node:http";
import type { AddressInfo } from "node:net";
import { after, before, beforeEach, test } from "node:test";
import { setTimeout as sleep } from "node:timers/promises";

const KEYS = { one: "key-of-the-first-project", two: "key-of-the-second-project" };
let asked: any[] = [];
let load = { running: 0, waiting: 0 };
let delay = 0;
let status = 200;
let stopped = 0;
let tells = true;
let content = '{"name":"سارة"}';

/** Plays the model server. */
const fake = createServer(async (request: IncomingMessage, response: ServerResponse) => {
  if (request.url === "/slots") return void response.end(JSON.stringify([{ is_processing: load.running > 0 }]));
  if (request.url === "/metrics" && !tells) return void response.writeHead(501).end();
  if (request.url === "/metrics") {
    return void response.end(`# HELP x\nllamacpp:requests_processing ${load.running}\nllamacpp:requests_deferred ${load.waiting}\n`);
  }
  let raw = "";
  for await (const part of request) raw += part;
  asked.push(JSON.parse(raw));
  response.on("close", () => response.writableEnded || stopped++);
  await sleep(delay);
  if (response.destroyed) return;
  response.writeHead(status).end(JSON.stringify({ choices: [{ message: { content }, finish_reason: "stop" }], usage: { prompt_tokens: 9, completion_tokens: 4 } }));
});

let url = "";
let server: typeof import("../src/main.ts").server;
const logged: string[] = [];

before(async () => {
  await new Promise<void>((done) => fake.listen(0, done));
  const hash = (key: string) => createHash("sha256").update(key).digest("hex");
  Object.assign(process.env, {
    PORT: "0", MODEL_URL: `http://127.0.0.1:${(fake.address() as AddressInfo).port}`, GATEWAY_KEYS: `one:${hash(KEYS.one)}, two:${hash(KEYS.two)}`,
    QUIET_MS: "20", LOOK_EVERY_MS: "5", GIVE_UP_MS: "1500", JOBS_PER_HOUR: "14", WAITING_PER_PROJECT: "2",
  });
  for (const name of ["log", "error"] as const) console[name] = (...parts: unknown[]) => void logged.push(parts.join(" "));
  ({ server } = await import("../src/main.ts"));
  if (!server.listening) await new Promise((done) => server.once("listening", done));
  url = `http://127.0.0.1:${(server.address() as AddressInfo).port}/v1/jobs`;
});
after(() => [fake, server].forEach((one) => (one.closeAllConnections(), one.close())));
beforeEach(() => {
  [asked, load, delay, status, stopped] = [[], { running: 0, waiting: 0 }, 0, 200, 0];
});

const call = async (method: string, path = "", body?: unknown, key: string | null = KEYS.one) => {
  const response = await fetch(url + path, { method, headers: key ? { Authorization: `Bearer ${key}` } : {}, ...(body !== undefined && { body: typeof body === "string" ? body : JSON.stringify(body) }) });
  const text = await response.text();
  return { code: response.status, body: text ? JSON.parse(text) : null };
};
const question = (text = "اسمي سارة") => ({ messages: [{ role: "user", content: text }], schema: { type: "object", properties: { name: { type: "string" } } } });
const ended = async (id: string, key = KEYS.one) => {
  for (;;) {
    const { body } = await call("GET", `/${id}`, undefined, key);
    if (["done", "failed"].includes(body.status)) return body;
    await sleep(5);
  }
};

test("a job is answered, and nothing of it is logged", async () => {
  const { code, body } = await call("POST", "", question("سر الأسرار"));
  assert.equal(code, 202);
  assert.deepEqual((await ended(body.id)).result, { text: content, data: { name: "سارة" }, is_cut: false, input_tokens: 9, output_tokens: 4 });
  assert.equal(asked[0].response_format.json_schema.schema.type, "object");
  assert.ok(logged.some((line) => line.startsWith("one done")));
  assert.ok(!logged.join().includes("الأسرار") && !logged.join().includes("سارة") && !logged.join().includes(KEYS.one));
});

test("only a known key gets in, and it sees its own jobs only", async () => {
  for (const key of [null, "a-key-that-nobody-was-given"]) assert.equal((await call("POST", "", question(), key)).code, 401);
  const { body } = await call("POST", "", question());
  await ended(body.id);
  assert.equal((await call("GET", `/${body.id}`, undefined, KEYS.two)).code, 404);
  assert.equal((await call("DELETE", `/${body.id}`, undefined, KEYS.two)).code, 404);
  assert.equal((await call("DELETE", `/${body.id}`)).code, 204);
  assert.equal((await call("GET", `/${body.id}`)).code, 404);
});

test("it waits for the dashboard, and steps aside when someone asks there", async () => {
  load = { running: 1, waiting: 0 };
  const { body } = await call("POST", "", question());
  await sleep(80);
  assert.equal(asked.length, 0);

  [load, delay] = [{ running: 0, waiting: 0 }, 300];
  while (asked.length === 0) await sleep(5);
  load = { running: 1, waiting: 1 };
  while (stopped === 0) await sleep(5);
  assert.equal((await call("GET", `/${body.id}`)).body.status, "queued");
  [load, delay] = [{ running: 0, waiting: 0 }, 0];
  assert.equal((await ended(body.id)).status, "done");
  assert.equal(asked.length, 2);
});

test("a model server that does not tell who waits is still asked when it is free", async () => {
  [tells, load] = [false, { running: 1, waiting: 0 }];
  const { body } = await call("POST", "", question());
  await sleep(60);
  assert.equal(asked.length, 0);
  load = { running: 0, waiting: 0 };
  assert.equal((await ended(body.id)).status, "done");
  tells = true;
});

test("a cancelled job stops, and the next one goes on", async () => {
  delay = 400;
  const first = (await call("POST", "", question())).body;
  const second = (await call("POST", "", question("التاني"), KEYS.two)).body;
  while (asked.length === 0) await sleep(5);
  await call("DELETE", `/${first.id}`);
  while (stopped === 0) await sleep(5);
  delay = 0;
  assert.equal((await ended(second.id, KEYS.two)).status, "done");
});

test("what can not be answered fails with a reason", async () => {
  status = 400;
  assert.match((await ended((await call("POST", "", question())).body.id)).error, /too long/);
  status = 500;
  assert.match((await ended((await call("POST", "", question())).body.id)).error, /did not answer/);
  [status, load] = [200, { running: 1, waiting: 0 }];
  assert.match((await ended((await call("POST", "", question())).body.id)).error, /busy/);
});

test("bad questions and too many of them are refused", async () => {
  for (const body of ["{", "null", {}, { messages: [] }, { messages: [{ role: "tool", content: "x" }] }, { ...question(), schema: [] }, { ...question(), max_tokens: 9999 }, question("س".repeat(20_001))]) {
    assert.equal((await call("POST", "", body)).code, 422);
  }
  assert.equal((await call("POST", "", question("س".repeat(70_000)))).code, 413);

  load = { running: 1, waiting: 0 };
  const codes = [];
  for (let i = 0; i < 3; i++) codes.push((await call("POST", "", question(), KEYS.two)).code);
  assert.deepEqual(codes, [202, 202, 429]);
  // The first project isn't held back by the second, but by its own hour.
  load = { running: 0, waiting: 0 };
  let last = 202;
  for (let i = 0; i < 14 && last === 202; i++) {
    const { code, body } = await call("POST", "", question());
    last = code;
    if (code === 202) await ended(body.id);
  }
  assert.equal(last, 429);
});
