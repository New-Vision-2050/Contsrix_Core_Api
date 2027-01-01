import { createHash } from "node:crypto";
import { createServer, type IncomingMessage, type ServerResponse } from "node:http";
import { config } from "./config.ts";
import { Jobs, type Job } from "./jobs.ts";
import type { Question } from "./model.ts";

const jobs = new Jobs();

export const server = createServer((request, response) => {
  handle(request, response).catch((error: unknown) => {
    console.error("request failed:", error instanceof Error ? error.message : error);
    if (!response.headersSent) send(response, 500, { error: "something went wrong" });
  });
});

async function handle(request: IncomingMessage, response: ServerResponse): Promise<void> {
  if (request.url === "/health") return void response.writeHead(200).end("ok");

  const key = request.headers.authorization?.match(/^Bearer (\S{20,200})$/)?.[1];
  const project = key && config.keys.get(createHash("sha256").update(key).digest("hex"));
  if (!project) return send(response, 401, { error: "unknown key" });

  if (request.url === "/v1/jobs" && request.method === "POST") {
    const body = await read(request);
    if (body === null) return send(response, 413, { error: `at most ${config.maxBytes} bytes` });
    const question = questionIn(body);
    if (typeof question === "string") return send(response, 422, { error: question });
    const job = jobs.add(project, question);
    if (typeof job === "number") {
      response.setHeader("Retry-After", String(job));
      return send(response, 429, { error: "too many jobs, try again later", retry_after: job });
    }
    return send(response, 202, shown(job));
  }

  const id = request.url?.match(/^\/v1\/jobs\/([0-9a-f-]{36})$/)?.[1];
  const job = id && jobs.find(project, id);
  if (!job) return send(response, 404, { error: "not found" });
  if (request.method === "GET") return send(response, 200, shown(job));
  if (request.method === "DELETE") {
    jobs.remove(job);
    return void response.writeHead(204).end();
  }
  send(response, 405, { error: "not allowed" });
}

function shown({ id, status, result, error }: Job) {
  return { id, status, ...(result && { result }), ...(error && { error }) };
}

function send(response: ServerResponse, status: number, body: object): void {
  response.writeHead(status, { "Content-Type": "application/json; charset=utf-8", "Cache-Control": "no-store" }).end(JSON.stringify(body));
}

async function read(request: IncomingMessage): Promise<string | null> {
  const parts: Buffer[] = [];
  let size = 0;
  for await (const part of request as AsyncIterable<Buffer>) {
    size += part.length;
    if (size > config.maxBytes) return null;
    parts.push(part);
  }
  return Buffer.concat(parts).toString("utf8");
}

/** The question, or what is wrong with it. */
function questionIn(json: string): Question | string {
  let body: unknown;
  try {
    body = JSON.parse(json);
  } catch {
    return "the body is not JSON";
  }
  const { messages, schema, max_tokens = 800 } = (isObject(body) ? body : {}) as Record<string, unknown>;
  const isMessage = (one: unknown): one is Question["messages"][number] =>
    isObject(one) && ["system", "user", "assistant"].includes(one.role as string) && typeof one.content === "string";
  if (!Array.isArray(messages) || messages.length === 0 || messages.length > 50 || !messages.every(isMessage)) {
    return "messages must be a list of {role: system | user | assistant, content: text}";
  }
  if (messages.reduce((sum, { content }) => sum + content.length, 0) > config.maxLetters) return `messages can have ${config.maxLetters} letters at most`;
  if (schema !== undefined && !isObject(schema)) return "schema must be a JSON schema";
  if (!Number.isInteger(max_tokens) || (max_tokens as number) < 1 || (max_tokens as number) > config.maxTokens) {
    return `max_tokens must be between 1 and ${config.maxTokens}`;
  }
  return {
    messages: messages.map(({ role, content }) => ({ role, content })),
    ...(schema !== undefined && { schema: schema as Record<string, unknown> }),
    max_tokens: max_tokens as number,
  };
}

function isObject(value: unknown): value is Record<string, unknown> {
  return typeof value === "object" && value !== null && !Array.isArray(value);
}

server.listen(config.port, () => console.log(`model gateway listening on ${config.port}, ${config.keys.size} projects`));
for (const signal of ["SIGTERM", "SIGINT"] as const) process.on(signal, () => process.exit(0));
