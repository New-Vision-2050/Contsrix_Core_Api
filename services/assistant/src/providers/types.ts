export type ToolDefinition = {
  name: string;
  description: string;
  parameters: Record<string, unknown>;
};

export type TurnContext = {
  provider: string;
  max_steps: number;
  system: string;
  tools: ToolDefinition[];
  messages: { role: "user" | "assistant"; content: string }[];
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
