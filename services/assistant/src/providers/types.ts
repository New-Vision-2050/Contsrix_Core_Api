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

export type UploadedFile = { id: string; name: string; kind: "table" | "pdf" | "docx" | "text" | "image" };

/** One question about a file. The answer is JSON in the shape of the schema. */
export type Ask = {
  id: string;
  system: string;
  user: string;
  schema: Schema;
  /**
   * Asked first, with true or false for each property of the schema. The answer then has the true ones and
   * the required ones, and no others: writing empty ones takes most of the time.
   */
  choose?: { question: string; schema: Schema };
  /** What to ask after that. */
  question?: string;
  max_tokens: number;
};

export type Schema = { properties?: Record<string, unknown>; required?: string[]; [keyword: string]: unknown };

/** What the backend says about an answer to one request, before anyone reads it. */
export type Guard = {
  /** Said to the model when the message asks for a change and the model only talks about it. */
  insist?: string | null;
  /** The message has the new value in it, so looking the record up is not the end of it. */
  saves?: boolean;
  /** What the user reads when the model says that it changed something, and it changed nothing. */
  nothing_done?: string | null;
  /** What the user reads instead of numbers that come from nowhere. */
  not_found?: string;
  /** The message asks for a fact about a record: what the model hears, and what the user reads, when it makes one up. */
  facts?: { reminder: string; not_found: string } | null;
};

/** What to ask about the last message before doing anything with it. The rules for it are in the system prompt. */
export type Understand = { when: "first" | "unsure"; looks: boolean; user: string; grammar: string; max_tokens: number };

/** One of the requests in a message. */
export type Request = Guard & {
  asked: { do: string; ask: string };
  message: string;
};

export type TurnContext = Prompt & Guard & {
  max_steps: number;
  /**
   * How to find out which requests are in the message: "first", or for a short question when the model is
   * unsure. "looks": the message is no question, so looking something up may not be it.
   */
  understand?: Understand | null;
  /** Files that came with the last message. */
  files?: UploadedFile[] | null;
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
  /** @param must  the tool that it has to call now */
  next(onText: (delta: string) => void, signal: AbortSignal, must?: string): Promise<Step>;
  addToolResults(results: { call: ToolCall; content: string }[]): void;
  /** Forgets the last answer and asks the question again, with this after it. */
  insist(reminder: string): void;
}
