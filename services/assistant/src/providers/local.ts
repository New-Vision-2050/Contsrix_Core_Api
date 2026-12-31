import { config } from "../config.ts";
import type { Session, Step, ToolCall, TurnContext } from "./types.ts";

type Message = {
  role: "system" | "user" | "assistant" | "tool";
  content: string;
  tool_calls?: { id: string; type: "function"; function: { name: string; arguments: string } }[];
  tool_call_id?: string;
};

type Chunk = {
  choices?: {
    delta?: {
      content?: string | null;
      tool_calls?: { index: number; id?: string; function?: { name?: string; arguments?: string } }[];
    };
  }[];
  usage?: { prompt_tokens: number; completion_tokens: number } | null;
};

/** A model on our own server, behind llama.cpp's OpenAI-compatible API. */
export function localSession(context: TurnContext): Session {
  const messages: Message[] = [{ role: "system", content: context.system }, ...context.messages];
  const tools = context.tools.map((tool) => ({ type: "function", function: tool }));

  return {
    model: config.local.model,

    async next(onText, signal): Promise<Step> {
      const response = await fetch(`${config.local.url}/v1/chat/completions`, {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        signal,
        body: JSON.stringify({
          messages,
          ...(tools.length > 0 && { tools }),
          stream: true,
          stream_options: { include_usage: true },
          temperature: 0,
          max_tokens: config.local.maxTokens,
          // Reuse the work already done on the system prompt and the tools: reading is slow on a CPU.
          cache_prompt: true,
          chat_template_kwargs: { enable_thinking: false },
        }),
      });
      if (!response.ok || !response.body) {
        throw new Error(`local model answered ${response.status}`);
      }

      let text = "";
      let usage = { prompt_tokens: 0, completion_tokens: 0 };
      const calls: { id: string; name: string; arguments: string }[] = [];

      for await (const chunk of readEvents(response.body)) {
        const delta = chunk.choices?.[0]?.delta;
        if (delta?.content) {
          text += delta.content;
          onText(delta.content);
        }
        for (const part of delta?.tool_calls ?? []) {
          const call = (calls[part.index] ??= { id: "", name: "", arguments: "" });
          call.id ||= part.id ?? "";
          call.name += part.function?.name ?? "";
          call.arguments += part.function?.arguments ?? "";
        }
        if (chunk.usage) usage = chunk.usage;
      }

      const toolCalls = calls.filter(Boolean).map((call, index): ToolCall => ({
        id: call.id || `call_${messages.length}_${index}`,
        name: call.name,
        arguments: parseArguments(call.arguments),
      }));

      messages.push({
        role: "assistant",
        content: text,
        ...(toolCalls.length > 0 && {
          tool_calls: toolCalls.map((call) => ({
            id: call.id,
            type: "function" as const,
            function: { name: call.name, arguments: JSON.stringify(call.arguments) },
          })),
        }),
      });

      return {
        text,
        toolCalls,
        inputTokens: usage.prompt_tokens,
        outputTokens: usage.completion_tokens,
        costUsd: 0,
      };
    },

    addToolResults(results) {
      for (const { call, content } of results) {
        messages.push({ role: "tool", tool_call_id: call.id, content });
      }
    },
  };
}

/** Broken JSON becomes an empty call; the backend refuses it and tells the model what is missing. */
function parseArguments(json: string): Record<string, unknown> {
  try {
    const value: unknown = JSON.parse(json || "{}");
    return value && typeof value === "object" && !Array.isArray(value) ? (value as Record<string, unknown>) : {};
  } catch {
    return {};
  }
}

async function* readEvents(body: ReadableStream<Uint8Array>): AsyncGenerator<Chunk> {
  let buffer = "";
  for await (const part of body.pipeThrough(new TextDecoderStream())) {
    buffer += part;
    const lines = buffer.split("\n");
    buffer = lines.pop() ?? "";
    for (const line of lines) {
      if (!line.startsWith("data:")) continue;
      const data = line.slice(5).trim();
      if (data === "" || data === "[DONE]") continue;
      const event = JSON.parse(data) as Chunk & { error?: { message?: string } };
      if (event.error) throw new Error(`local model: ${event.error.message ?? "error"}`);
      yield event;
    }
  }
}
