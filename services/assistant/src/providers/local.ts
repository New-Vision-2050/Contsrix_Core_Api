import { config } from "../config.ts";
import { OPEN, readCalls, startOfCall } from "./calls.ts";
import type { Ask, Prompt, Request, Schema, Session, Step, ToolCall, TurnContext, Understand } from "./types.ts";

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

/** llama.cpp's own numbers: tokens it remembered, tokens it had to read, and how long that took. */
export type Timings = { cache_n: number; prompt_n: number; prompt_ms: number };

/** A model on our own server, behind llama.cpp's OpenAI-compatible API. */
export function localSession(context: TurnContext): Session {
  const messages: Message[] = [{ role: "system", content: context.system }, ...context.messages.flatMap(asPlayed)];
  const tools = toolsOf(context);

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
        ...(toolCalls.length > 0 && { tool_calls: toolCalls.map(asRequested) }),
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

    insist(reminder) {
      // What it did since is dropped, a lookup too: only the question stays.
      const question = messages.findLast((message) => message.role === "user" && typeof message.content === "string")!;
      messages.length = messages.indexOf(question);
      messages.push({ role: "user", content: `${question.content}\n(${reminder})` });
    },
  };
}

export type Answer = { value: unknown; isCut: boolean; inputTokens: number; outputTokens: number };

/**
 * Asks which requests are in the last message, as lines of text. The prompt is that of the answer itself up to
 * the message, so there is nothing to read but the message.
 */
export function understandLocally(context: TurnContext, { user, grammar, max_tokens }: Understand, signal: AbortSignal): Promise<Answer> {
  return complete(context, user, "", grammar, max_tokens, signal);
}

/**
 * The calls that a request needs. What kind of request it is, is known: the start of the call is written for
 * the model, and the grammar leaves it nothing but to finish it.
 */
export async function callLocally(context: TurnContext, { asked, message }: { asked: Request["asked"] | null; message: string }, signal: AbortSignal): Promise<Answer & { calls: ToolCall[] }> {
  const { start, grammar } = startOfCall(context.tools, asked?.do ?? "show");
  const answer = await complete(context, message, `${OPEN}${start}`, grammar, MOST_OF_CALL, signal);
  return { ...answer, calls: answer.isCut ? [] : readCalls(`${OPEN}${start}${answer.value as string}`) };
}

const MOST_OF_CALL = 500;

async function complete(context: TurnContext, user: string, start: string, grammar: string, max: number, signal: AbortSignal): Promise<Answer> {
  const messages = [{ role: "system", content: context.system }, ...context.messages.slice(0, -1).flatMap(asPlayed), { role: "user", content: user }];
  const tools = toolsOf(context);
  // The chat endpoint takes no grammar beside tools.
  const { prompt } = await post<{ prompt: string }>("/apply-template", { messages, ...(tools.length > 0 && { tools }), chat_template_kwargs: { enable_thinking: false } }, signal);
  const { content, stop_type, timings } = await post<{ content: string; stop_type: string; timings: Timings & { predicted_n: number } }>(
    "/completion",
    { prompt: prompt + start, grammar, temperature: 0, n_predict: max, cache_prompt: true },
    signal,
  );
  return { value: content, isCut: stop_type === "limit", inputTokens: timings.cache_n + timings.prompt_n, outputTokens: timings.predicted_n };
}

async function post<T>(path: string, body: unknown, signal: AbortSignal): Promise<T> {
  const send = () => fetch(config.local.url + path, { method: "POST", headers: { "Content-Type": "application/json" }, signal, body: JSON.stringify(body) });
  // A connection that the model server closed while it was kept open: asking again changes nothing.
  const response = await send().catch((error: unknown) => {
    if (signal.aborted) throw error;
    return send();
  });
  if (!response.ok) throw new Error(`local model answered ${response.status}`);
  return (await response.json()) as T;
}

/** One question that stands on its own, answered with JSON in the shape that was asked for. */
export async function askLocalModel(ask: Ask, signal: AbortSignal): Promise<Answer> {
  const messages: Message[] = [{ role: "system", content: ask.system }];
  if (!ask.choose) return answer([...messages, { role: "user", content: ask.user }], ask.schema, ask.max_tokens, signal);

  messages.push({ role: "user", content: `${ask.user}\n\n${ask.choose.question}` });
  const first = await answer(messages, ask.choose.schema, ask.max_tokens, signal);
  const choice = first.value as Record<string, unknown>;
  const needed = Object.entries(ask.schema.properties ?? {}).filter(([name]) => choice[name] === true || ask.schema.required?.includes(name));
  const schema = { ...ask.schema, properties: Object.fromEntries(needed), required: needed.map(([name]) => name) };
  messages.push({ role: "assistant", content: JSON.stringify(choice) }, { role: "user", content: ask.question ?? "" });
  const second = await answer(messages, schema, ask.max_tokens, signal);

  return { ...second, inputTokens: first.inputTokens + second.inputTokens, outputTokens: first.outputTokens + second.outputTokens };
}

async function answer(messages: Message[], schema: Schema, maxTokens: number, signal: AbortSignal): Promise<Answer> {
  const response = await fetch(`${config.local.url}/v1/chat/completions`, {
    method: "POST",
    headers: { "Content-Type": "application/json" },
    signal,
    body: JSON.stringify({
      messages,
      response_format: { type: "json_schema", json_schema: { name: "answer", schema } },
      temperature: 0,
      max_tokens: maxTokens,
      cache_prompt: true,
      chat_template_kwargs: { enable_thinking: false },
    }),
  });
  if (!response.ok) throw new Error(`local model answered ${response.status}`);
  const { choices, usage } = (await response.json()) as {
    choices: { message: { content: string | null }; finish_reason: string }[];
    usage: { prompt_tokens: number; completion_tokens: number };
  };
  const isCut = choices[0]?.finish_reason === "length";
  const json = choices[0]?.message.content ?? "";
  return { value: parseJson(isCut ? closed(json) : json) ?? {}, isCut, inputTokens: usage.prompt_tokens, outputTokens: usage.completion_tokens };
}

/** JSON that stops in the middle, without its last entry, which may be half of one. */
export function closed(json: string): string {
  let open: string[] = [];
  let whole = "";
  let inText = false;
  for (let at = 0; at < json.length; at++) {
    const letter = json[at]!;
    if (inText) {
      if (letter === "\\") at++;
      else if (letter === '"') inText = false;
      continue;
    }
    if (letter === '"') inText = true;
    else if (letter === "{") open = [...open, "}"];
    else if (letter === "[") open = [...open, "]"];
    else if (letter === "}" || letter === "]") open = open.slice(0, -1);
    if (letter === ",") whole = json.slice(0, at) + open.toReversed().join("");
    else if (letter === "}" || letter === "]") whole = json.slice(0, at + 1) + open.toReversed().join("");
  }
  return whole;
}

/** An old answer that came from tools: first the calls, then what they gave. */
function asPlayed({ role, content, calls }: TurnContext["messages"][number], index: number): Message[] {
  if (!calls?.length) return [{ role, content }];
  const [first, ...others] = calls.map((call, position) => ({ ...call, id: `old_${index}_${position}` }));
  return [
    { role: "assistant", content: "", tool_calls: [first!, ...others].map(asRequested) },
    { role: "tool", tool_call_id: first!.id, content },
    ...others.map((call): Message => ({ role: "tool", tool_call_id: call.id, content: "" })),
  ];
}

function asRequested(call: ToolCall) {
  return { id: call.id, type: "function" as const, function: { name: call.name, arguments: JSON.stringify(call.arguments) } };
}

function toolsOf(prompt: Prompt) {
  return prompt.tools.map((tool) => ({ type: "function", function: tool }));
}

/**
 * Makes the model read the part that all questions share, and keep it. Takes half a minute on a
 * CPU the first time, and almost nothing when the model still has it.
 */
export async function warmLocalModel(prompt: Prompt): Promise<Timings> {
  const response = await fetch(`${config.local.url}/v1/chat/completions`, {
    method: "POST",
    headers: { "Content-Type": "application/json" },
    signal: AbortSignal.timeout(240_000),
    body: JSON.stringify({
      messages: [
        { role: "system", content: prompt.system },
        { role: "user", content: "هلا" },
      ],
      ...(prompt.tools.length > 0 && { tools: toolsOf(prompt) }),
      temperature: 0,
      max_tokens: 1,
      cache_prompt: true,
      chat_template_kwargs: { enable_thinking: false },
    }),
  });
  if (!response.ok) throw new Error(`local model answered ${response.status}`);
  return ((await response.json()) as { timings: Timings }).timings;
}

/** Broken JSON becomes an empty call; the backend refuses it and tells the model what is missing. */
function parseArguments(json: string): Record<string, unknown> {
  return withoutTags(asObject(parseJson(json)) ?? {});
}

/** Now and then the model closes the call too early, and its tags and the values end up in the first argument. */
function withoutTags(given: Record<string, unknown>): Record<string, unknown> {
  const tidy: Record<string, unknown> = {};
  for (const [name, value] of Object.entries(given)) {
    const at = typeof value === "string" ? value.search(/\s*<\/?(function|tool_call|parameter)\b/) : -1;
    if (typeof value !== "string" || at < 0) {
      tidy[name] = value;
      continue;
    }
    tidy[name] = value.slice(0, at);
    const values = asObject(parseJson(value.slice(at).match(/\{.*\}/s)?.[0] ?? ""));
    if (values && !("values" in given)) tidy.values = values;
  }
  return tidy;
}

function asObject(value: unknown): Record<string, unknown> | undefined {
  return value && typeof value === "object" && !Array.isArray(value) ? (value as Record<string, unknown>) : undefined;
}

function parseJson(json: string): unknown {
  try {
    return JSON.parse(json);
  } catch {
    return undefined;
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
