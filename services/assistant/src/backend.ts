import { config } from "./config.ts";
import type { Prompt, ToolCall, TurnContext } from "./providers/types.ts";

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

  async tool(call: ToolCall, signal: AbortSignal): Promise<ToolOutput> {
    const path = `/tools/${encodeURIComponent(call.name)}`;
    const { answer, card, ...data } = await this.#call<{ answer?: string; card?: unknown }>("POST", path, { arguments: call.arguments }, signal);
    return { content: JSON.stringify(data), answer, card };
  }

  finish(result: TurnResult): Promise<unknown> {
    return this.#call("POST", "/finish", result, AbortSignal.timeout(10_000));
  }

  #call<T>(method: string, path: string, body: unknown, signal: AbortSignal): Promise<T> {
    return callBackend<T>(method, `/turn${path}`, body, signal, { "X-Assistant-Turn": this.#token });
  }
}

/** The text in front of every question. It belongs to no user. */
export function fetchPrompt(): Promise<Prompt> {
  return callBackend("GET", "/prompt", undefined, AbortSignal.timeout(30_000));
}

async function callBackend<T>(
  method: string,
  path: string,
  body: unknown,
  signal: AbortSignal,
  headers: Record<string, string> = {},
): Promise<T> {
  const response = await fetch(`${config.backendUrl}/api/v1/assistant${path}`, {
    method,
    signal: AbortSignal.any([signal, AbortSignal.timeout(30_000)]),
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
  return (await response.json()) as T;
}
