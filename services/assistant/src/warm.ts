import { fetchPrompt } from "./backend.ts";
import { config } from "./config.ts";
import { warmLocalModel } from "./providers/local.ts";

/**
 * Keeps the shared part of the prompt in the model's memory, so nobody waits for it. Runs again and
 * again because the model server can restart on its own, and another deployment can push it out.
 */
export function keepWarm(isBusy: () => boolean): void {
  const again = (ms: number) => setTimeout(run, ms).unref();

  async function run(): Promise<void> {
    if (isBusy()) return void again(config.warmEveryMs);
    try {
      const prompt = await fetchPrompt();
      if (prompt.provider === "local") {
        const { prompt_n, prompt_ms } = await warmLocalModel(prompt);
        if (prompt_n > 100) console.log(`model warmed up: read ${prompt_n} tokens in ${Math.round(prompt_ms / 1000)}s`);
      }
      again(config.warmEveryMs);
    } catch (error) {
      // Right after a deploy the backend and the model are still starting.
      console.log("model is not warm yet:", error instanceof Error ? error.message : error);
      again(Math.min(15_000, config.warmEveryMs));
    }
  }

  again(0);
}
