import { fetchPrompt } from "./backend.ts";
import { localSession, warmLocalModel } from "./providers/local.ts";

/** For the deploy log: how long a user waits for the model. The questions are made up. */
const prompt = await fetchPrompt();
const seconds = async (work: () => Promise<unknown>) => {
  const start = performance.now();
  await work();
  return ((performance.now() - start) / 1000).toFixed(1);
};
const ask = (content: string) =>
  localSession({ ...prompt, max_steps: 1, messages: [{ role: "user", content }] }).next(() => {}, AbortSignal.timeout(120_000));

const warm = await warmLocalModel(prompt);
console.log(`Assistant: warming up read ${warm.prompt_n} of ${warm.prompt_n + warm.cache_n} tokens in ${(warm.prompt_ms / 1000).toFixed(1)}s`);
console.log(`Assistant: greeting ${await seconds(() => ask("هلا"))}s, understanding a question ${await seconds(() => ask("من تأخر أمس؟"))}s`);
