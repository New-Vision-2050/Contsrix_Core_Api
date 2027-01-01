export type ToolDefinition = {
  name: string;
  description: string;
  parameters: Record<string, unknown>;
};

/** The same for every user and every question, so the model server keeps it in memory. */
export type Prompt = {
  provider: string;
  system: string;
  tools: ToolDefinition[];
};

export type TurnContext = Prompt & {
  max_steps: number;
  messages: { role: "user" | "assistant"; content: string; calls?: Omit<ToolCall, "id">[] }[];
};

export type ToolCall = { id: string; name: string; arguments: Record<string, unknown> };

export type Step = {
  text: string;
  /** Empty when the model has given its answer. */
  toolCalls: ToolCall[];
  inputTokens: number;
  outputTokens: number;
  costUsd: number;
};

/** One conversation with one model. It keeps the history in the format that model needs. */
export interface Session {
  readonly model: string;
  next(onText: (delta: string) => void, signal: AbortSignal): Promise<Step>;
  addToolResults(results: { call: ToolCall; content: string }[]): void;
}
