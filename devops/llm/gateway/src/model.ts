import { config } from "./config.ts";

export type Question = {
  messages: { role: "system" | "user" | "assistant"; content: string }[];
  schema?: Record<string, unknown>;
  max_tokens: number;
};

export type Answer = { text: string; data?: unknown; is_cut: boolean; input_tokens: number; output_tokens: number };

/** The model read the question and can't take it: asking again won't help. */
export class QuestionRefused extends Error {}

export async function ask(question: Question, signal: AbortSignal): Promise<Answer> {
  const response = await fetch(`${config.modelUrl}/v1/chat/completions`, {
    method: "POST",
    headers: { "Content-Type": "application/json" },
    signal,
    body: JSON.stringify({
      messages: question.messages,
      ...(question.schema && { response_format: { type: "json_schema", json_schema: { name: "answer", schema: question.schema } } }),
      temperature: 0,
      max_tokens: question.max_tokens,
      chat_template_kwargs: { enable_thinking: false },
    }),
  });
  if (response.status === 400) throw new QuestionRefused("the model can't take this question: it is too long, or the schema is not supported");
  if (!response.ok) throw new Error(`model answered ${response.status}`);

  const { choices, usage } = (await response.json()) as {
    choices: { message: { content: string | null }; finish_reason: string }[];
    usage: { prompt_tokens: number; completion_tokens: number };
  };
  const text = choices[0]?.message.content ?? "";
  const isCut = choices[0]?.finish_reason === "length";
  return {
    text,
    ...(question.schema && !isCut && { data: JSON.parse(text) }),
    is_cut: isCut,
    input_tokens: usage.prompt_tokens,
    output_tokens: usage.completion_tokens,
  };
}

/** How many questions the model is on, and how many wait behind them. */
export async function load(): Promise<{ running: number; waiting: number }> {
  const response = await fetch(`${config.modelUrl}/metrics`, { signal: AbortSignal.timeout(5_000) });
  if (response.status === 501) return { running: await slotsInUse(), waiting: 0 };
  if (!response.ok) throw new Error(`model answered ${response.status}`);
  const text = await response.text();
  const read = (name: string) => {
    const value = text.match(new RegExp(`^llamacpp:${name}\\s+(\\S+)`, "m"))?.[1];
    if (value === undefined) throw new Error(`the model does not tell ${name}`);
    return Number(value);
  };
  return { running: read("requests_processing"), waiting: read("requests_deferred") };
}

/** For a model server that was started without --metrics: it doesn't tell who waits. */
async function slotsInUse(): Promise<number> {
  const response = await fetch(`${config.modelUrl}/slots`, { signal: AbortSignal.timeout(5_000) });
  if (!response.ok) throw new Error(`model answered ${response.status}`);
  return ((await response.json()) as { is_processing: boolean }[]).filter((slot) => slot.is_processing).length;
}
