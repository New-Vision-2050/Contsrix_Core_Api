import { Backend, type TurnResult } from "./backend.ts";
import { anthropicSession } from "./providers/anthropic.ts";
import { localSession } from "./providers/local.ts";
import type { Session, TurnContext } from "./providers/types.ts";

export type TurnEvent =
  | { type: "text"; delta: string }
  | { type: "tool"; name: string }
  | { type: "card"; card: unknown }
  | { type: "done" }
  | { type: "error"; code: "expired" | "failed" };

function sessionFor(context: TurnContext): Session {
  return context.provider === "anthropic" ? anthropicSession(context) : localSession(context);
}

/** Answers one question: ask the model, run the tools it asks for through the backend, repeat. */
export async function runTurn(token: string, emit: (event: TurnEvent) => void, signal: AbortSignal): Promise<void> {
  const backend = new Backend(token);
  const context = await backend.context(signal);
  const result: TurnResult = { status: "failed", input_tokens: 0, output_tokens: 0, cost_usd: 0 };
  let text = "";

  try {
    const session = sessionFor(context);
    result.model = session.model;

    for (let step = 1; ; step++) {
      if (step > context.max_steps) throw new Error("too many steps");

      const answer = await session.next((delta) => {
        text += delta;
        emit({ type: "text", delta });
      }, signal);
      result.input_tokens += answer.inputTokens;
      result.output_tokens += answer.outputTokens;
      result.cost_usd += answer.costUsd;

      if (answer.toolCalls.length === 0) break;

      if (text !== "" && !text.endsWith("\n\n")) {
        text += "\n\n";
        emit({ type: "text", delta: "\n\n" });
      }
      const results = [];
      for (const call of answer.toolCalls) {
        emit({ type: "tool", name: call.name });
        const { card, ...output } = await backend.tool(call, signal);
        if (card) emit({ type: "card", card });
        results.push({ call, ...output });
      }
      const answers = results.map((result) => result.answer).filter((written) => written !== undefined);
      if (answers.length === results.length) {
        const delta = answers.join("\n\n");
        text += delta;
        emit({ type: "text", delta });
        break;
      }
      session.addToolResults(results);
    }

    if (text.trim() === "") throw new Error("empty answer");
    result.status = "done";
    result.text = text.trim();
  } catch (error) {
    // Only the kind of error goes to the record, never the content of the chat.
    result.error = signal.aborted ? "client left" : String(error instanceof Error ? error.message : error).slice(0, 250);
    throw error;
  } finally {
    await backend.finish(result).catch((error: unknown) => console.error("finish failed:", String(error)));
  }

  emit({ type: "done" });
}
