import { config } from "./config.ts";
import type { ToolCall, TurnContext } from "./providers/types.ts";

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

/** The backend, through one turn token. Every permission is decided there. */
export class Backend {
  readonly #token: string;

  constructor(token: string) {
    this.#token = token;
  }

  context(signal: AbortSignal): Promise<TurnContext> {
    return this.#call("GET", "", undefined, signal);
  }

  async tool(call: ToolCall, signal: AbortSignal): Promise<string> {
    const result = await this.#call("POST", `/tools/${encodeURIComponent(call.name)}`, { arguments: call.arguments }, signal);
    return JSON.stringify(result);
  }

  finish(result: TurnResult): Promise<unknown> {
    return this.#call("POST", "/finish", result, AbortSignal.timeout(10_000));
  }

  async #call<T>(method: string, path: string, body: unknown, signal: AbortSignal): Promise<T> {
    const response = await fetch(`${config.backendUrl}/api/v1/assistant/turn${path}`, {
      method,
      signal: AbortSignal.any([signal, AbortSignal.timeout(30_000)]),
      headers: {
        Accept: "application/json",
        "Content-Type": "application/json",
        "X-Assistant-Turn": this.#token,
        "X-Assistant-Secret": config.serviceSecret,
      },
      ...(body !== undefined && { body: JSON.stringify(body) }),
    });
    if (response.status === 401 || response.status === 403) throw new TurnRefused();
    if (!response.ok) throw new Error(`backend answered ${response.status} on ${path || "/"}`);
    return (await response.json()) as T;
  }
}
