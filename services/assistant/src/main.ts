import { createHash } from "node:crypto";
import { createServer } from "node:http";
import { TurnRefused } from "./backend.ts";
import { config } from "./config.ts";
import { runTurn, type TurnEvent } from "./turn.ts";
import { keepWarm } from "./warm.ts";

const CORS = {
  // No cookies are involved: the only key is the turn token, in a header.
  "Access-Control-Allow-Origin": "*",
  "Access-Control-Allow-Headers": "X-Assistant-Turn, Content-Type",
  "Access-Control-Allow-Methods": "POST, OPTIONS",
  "Access-Control-Max-Age": "86400",
};

const running = new Set<string>();

export const server = createServer((request, response) => {
  if (request.url === "/health") {
    response.writeHead(200).end("ok");
    return;
  }
  if (request.url !== "/assistant-stream") {
    response.writeHead(404).end();
    return;
  }
  if (request.method === "OPTIONS") {
    response.writeHead(204, CORS).end();
    return;
  }

  const token = request.headers["x-assistant-turn"];
  if (request.method !== "POST" || typeof token !== "string" || token.length > 200) {
    response.writeHead(400, CORS).end();
    return;
  }

  const key = createHash("sha256").update(token).digest("hex");
  if (running.has(key)) {
    response.writeHead(409, CORS).end();
    return;
  }
  running.add(key);

  response.writeHead(200, {
    ...CORS,
    "Content-Type": "text/event-stream; charset=utf-8",
    "Cache-Control": "no-store",
    "X-Accel-Buffering": "no",
  });
  response.flushHeaders();

  const emit = (event: TurnEvent) => response.write(`data: ${JSON.stringify(event)}\n\n`);
  // A model on a CPU can think for a while. Keep proxies from closing the quiet connection.
  const heartbeat = setInterval(() => response.write(": wait\n\n"), 10_000);
  const abort = new AbortController();
  response.on("close", () => abort.abort());

  runTurn(token, emit, abort.signal)
    .catch((error: unknown) => {
      if (!(error instanceof TurnRefused) && !abort.signal.aborted) {
        console.error("turn failed:", error instanceof Error ? error.message : error, error instanceof Error && error.cause ? error.cause : "");
      }
      emit({ type: "error", code: error instanceof TurnRefused ? "expired" : "failed" });
    })
    .finally(() => {
      clearInterval(heartbeat);
      running.delete(key);
      response.end();
    });
});

server.listen(config.port, () => console.log(`assistant listening on ${config.port}, backend ${config.backendUrl}`));
keepWarm(() => running.size > 0);
for (const signal of ["SIGTERM", "SIGINT"] as const) {
  process.on(signal, () => {
    server.close(() => process.exit(0));
    server.closeIdleConnections();
  });
}
