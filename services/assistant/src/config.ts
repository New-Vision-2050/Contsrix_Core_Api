function required(name: string): string {
  const value = process.env[name];
  if (!value) throw new Error(`${name} is not set`);
  return value;
}

export const config = {
  port: Number(process.env.PORT ?? 8080),
  backendUrl: required("BACKEND_URL").replace(/\/$/, ""),
  serviceSecret: required("ASSISTANT_SERVICE_SECRET"),
  warmEveryMs: Number(process.env.WARM_EVERY_MS ?? 120_000),
  local: {
    url: (process.env.LOCAL_MODEL_URL ?? "http://constrix-llm:8080").replace(/\/$/, ""),
    model: process.env.LOCAL_MODEL_NAME ?? "local",
    maxTokens: Number(process.env.LOCAL_MODEL_MAX_TOKENS ?? 700),
  },
  anthropic: {
    apiKey: process.env.ANTHROPIC_API_KEY ?? "",
    model: process.env.ANTHROPIC_MODEL ?? "claude-opus-5-6",
    effort: (process.env.ANTHROPIC_EFFORT ?? "medium") as "low" | "medium" | "high",
    // USD per million tokens, for the monthly limit kept by the backend.
    price: {
      input: Number(process.env.ANTHROPIC_PRICE_INPUT ?? 4),
      output: Number(process.env.ANTHROPIC_PRICE_OUTPUT ?? 20),
      cacheRead: Number(process.env.ANTHROPIC_PRICE_CACHE_READ ?? 0.2),
      cacheWrite: Number(process.env.ANTHROPIC_PRICE_CACHE_WRITE ?? 5),
    },
  },
};
