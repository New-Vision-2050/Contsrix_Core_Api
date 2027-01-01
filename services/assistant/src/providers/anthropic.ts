import Anthropic from "@anthropic-ai/sdk";
import { config } from "../config.ts";
import type { Session, Step, TurnContext } from "./types.ts";

/** Claude API. The backend sends it only names, job titles and attendance (Tool::fields). */
export function anthropicSession(context: TurnContext): Session {
  if (!config.anthropic.apiKey) throw new Error("ANTHROPIC_API_KEY is not set");

  const client = new Anthropic({ apiKey: config.anthropic.apiKey });
  const messages: Anthropic.Beta.BetaMessageParam[] = context.messages.map(({ role, content }) => ({ role, content }));
  const tools: Anthropic.Beta.BetaTool[] = context.tools.map((tool) => ({
    name: tool.name,
    description: tool.description,
    input_schema: tool.parameters as Anthropic.Beta.BetaTool.InputSchema,
  }));

  return {
    model: config.anthropic.model,

    async next(onText, signal): Promise<Step> {
      const stream = client.beta.messages.stream(
        {
          model: config.anthropic.model,
          max_tokens: 16000,
          system: context.system,
          ...(tools.length > 0 && { tools }),
          messages,
          output_config: { effort: config.anthropic.effort },
          cache_control: { type: "ephemeral" },
          // A declined request is retried on another Claude model inside the same call.
          betas: ["server-side-fallback-2026-07-01"],
          fallbacks: "default",
        },
        { signal },
      );
      stream.on("text", onText);
      const message = await stream.finalMessage();

      if (message.stop_reason !== "end_turn" && message.stop_reason !== "tool_use") {
        throw new Error(`stopped early: ${message.stop_reason}`);
      }

      // The whole content goes back unchanged: thinking blocks are tied to the conversation.
      messages.push({ role: "assistant", content: message.content });

      const { usage } = message;
      const cacheRead = usage.cache_read_input_tokens ?? 0;
      const cacheWrite = usage.cache_creation_input_tokens ?? 0;
      const { price } = config.anthropic;

      return {
        text: message.content.flatMap((block) => (block.type === "text" ? [block.text] : [])).join(""),
        toolCalls:
          message.stop_reason === "tool_use"
            ? message.content.flatMap((block) =>
                block.type === "tool_use"
                  ? [{ id: block.id, name: block.name, arguments: (block.input ?? {}) as Record<string, unknown> }]
                  : [],
              )
            : [],
        inputTokens: usage.input_tokens + cacheRead + cacheWrite,
        outputTokens: usage.output_tokens,
        costUsd:
          (usage.input_tokens * price.input +
            usage.output_tokens * price.output +
            cacheRead * price.cacheRead +
            cacheWrite * price.cacheWrite) /
          1_000_000,
      };
    },

    addToolResults(results) {
      messages.push({
        role: "user",
        content: results.map(({ call, content }) => ({ type: "tool_result" as const, tool_use_id: call.id, content })),
      });
    },

    insist(reminder) {
      // What it did since is dropped, a lookup too: only the question stays.
      const question = messages.findLast((message) => message.role === "user" && typeof message.content === "string")!;
      messages.length = messages.indexOf(question);
      messages.push({ role: "user", content: `${question.content}\n(${reminder})` });
    },
  };
}
