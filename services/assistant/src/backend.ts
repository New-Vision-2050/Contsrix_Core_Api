import { config } from "./config.ts";
import type { Ask, Prompt, Request, ToolCall, TurnContext } from "./providers/types.ts";

export class TurnRefused extends Error {}

export type TurnResult = {
  status: "done" | "failed";
  text?: string;
  model?: string;
  input_tokens: number;
  output_tokens: number;
  cost_usd: number;
  error?: string;
};

export type ToolOutput = {
  /** What the model reads. */
  content: string;
  /** The finished answer, written by the backend. The model has nothing to add to it. */
  answer?: string | undefined;
  /** A change the user has to confirm. For the dashboard only: the model never sees it. */
  card?: unknown;
};

/** The backend, through one turn token. Every permission is decided there. */
export class Backend {
  readonly #token: string;

  constructor(token: string) {
    this.#token = token;
  }

  context(signal: AbortSignal): Promise<TurnContext> {
    return this.#call("GET", "", undefined, signal);
  }

  async tool(call: ToolCall, signal: AbortSignal, asked?: Request["asked"] & { is_first: boolean }): Promise<ToolOutput> {
    const path = `/tools/${encodeURIComponent(call.name)}`;
    return output(await this.#call("POST", path, { arguments: call.arguments, ...(asked && { asked }) }, signal));
  }

  /** What the model made of the message. Gives the requests in it, or none when there is nothing to go by. */
  async understood(answer: unknown, signal: AbortSignal): Promise<Request[]> {
    return (await this.#call<{ requests: Request[] }>("POST", "/understood", { answer }, signal)).requests;
  }

  async file(id: string, signal: AbortSignal): Promise<Uint8Array> {
    const response = await request("GET", `/turn/files/${encodeURIComponent(id)}`, undefined, signal, { "X-Assistant-Turn": this.#token });
    return new Uint8Array(await response.arrayBuffer());
  }

  /** What was read in the files that are not tables. Gives what the model has to say about them. */
  async read(texts: Record<string, string>, signal: AbortSignal): Promise<Ask[]> {
    return (await this.#call<{ asks: Ask[] }>("POST", "/files/read", { texts }, signal)).asks;
  }

  async fill(answers: Record<string, unknown>, isCut: boolean, signal: AbortSignal): Promise<ToolOutput> {
    return output(await this.#call("POST", "/files/fill", { answers, is_cut: isCut }, signal));
  }

  finish(result: TurnResult): Promise<unknown> {
    return this.#call("POST", "/finish", result, AbortSignal.timeout(10_000));
  }

  #call<T>(method: string, path: string, body: unknown, signal: AbortSignal): Promise<T> {
    return callBackend<T>(method, `/turn${path}`, body, signal, { "X-Assistant-Turn": this.#token });
  }
}

function output({ answer, card, ...data }: { answer?: string; card?: unknown }): ToolOutput {
  return { content: JSON.stringify(data), answer, card };
}

/** The text in front of every question. It belongs to no user. */
export function fetchPrompt(): Promise<Prompt> {
  return callBackend("GET", "/prompt", undefined, AbortSignal.timeout(30_000));
}

async function callBackend<T>(...options: Parameters<typeof request>): Promise<T> {
  return (await (await request(...options)).json()) as T;
}

async function request(
  method: string,
  path: string,
  body: unknown,
  signal: AbortSignal,
  headers: Record<string, string> = {},
): Promise<Response> {
  const response = await fetch(`${config.backendUrl}/api/v1/assistant${path}`, {
    method,
    signal: AbortSignal.any([signal, AbortSignal.timeout(60_000)]),
    headers: {
      Accept: "application/json",
      "Content-Type": "application/json",
      "X-Assistant-Secret": config.serviceSecret,
      ...headers,
    },
    ...(body !== undefined && { body: JSON.stringify(body) }),
  });
  if (response.status === 401 || response.status === 403) throw new TurnRefused();
  if (!response.ok) throw new Error(`backend answered ${response.status} on ${path}`);
  return response;
}
