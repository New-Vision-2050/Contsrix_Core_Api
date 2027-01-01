import { randomUUID } from "node:crypto";
import { setTimeout as sleep } from "node:timers/promises";
import { config } from "./config.ts";
import { ask, load, QuestionRefused, type Answer, type Question } from "./model.ts";

export type Job = {
  id: string;
  project: string;
  status: "queued" | "running" | "done" | "failed";
  question: Question | null;
  result?: Answer;
  error?: string;
  createdAt: number;
  finishedAt?: number;
  stop: AbortController;
};

/**
 * Questions of other projects, in memory only, one at a time. The model is there for the dashboard
 * first: a job starts when nobody uses it, and steps aside as soon as someone waits.
 */
export class Jobs {
  private readonly jobs = new Map<string, Job>();
  private readonly asked = new Map<string, number[]>();
  private isWorking = false;

  /** Seconds to wait when the project asked for too much, or the new job. */
  add(project: string, question: Question): Job | number {
    this.forgetOld();
    const now = Date.now();
    const times = (this.asked.get(project) ?? []).filter((time) => time > now - 3_600_000);
    if (times.length >= config.jobsPerHour) return Math.ceil((times[0]! + 3_600_000 - now) / 1000);
    if (this.open().filter((job) => job.project === project).length >= config.waitingPerProject) return 60;

    this.asked.set(project, [...times, now]);
    const job: Job = { id: randomUUID(), project, status: "queued", question, createdAt: now, stop: new AbortController() };
    this.jobs.set(job.id, job);
    void this.work();
    return job;
  }

  /** A project finds its own jobs only. */
  find(project: string, id: string): Job | undefined {
    this.forgetOld();
    const job = this.jobs.get(id);
    return job?.project === project ? job : undefined;
  }

  remove(job: Job): void {
    this.jobs.delete(job.id);
    job.stop.abort();
  }

  private open(): Job[] {
    return [...this.jobs.values()].filter((job) => job.status === "queued" || job.status === "running");
  }

  private forgetOld(): void {
    for (const job of this.jobs.values()) {
      if (job.finishedAt && job.finishedAt < Date.now() - config.keepMs) this.jobs.delete(job.id);
    }
  }

  private async work(): Promise<void> {
    if (this.isWorking) return;
    this.isWorking = true;
    for (let job = this.open()[0]; job; job = this.open()[0]) await this.run(job);
    this.isWorking = false;
  }

  private async run(job: Job): Promise<void> {
    const until = job.createdAt + config.giveUpMs;
    while (!job.stop.signal.aborted) {
      try {
        if (!(await this.modelIsFree(job, until))) return this.finish(job, "the model is busy, try again later");
        job.status = "running";
        const answer = await this.askUntilSomeoneWaits(job);
        if (answer) return this.finish(job, null, answer);
        job.status = "queued";
      } catch (error) {
        if (job.stop.signal.aborted) return;
        if (!(error instanceof QuestionRefused)) console.error(`${job.project} ${job.id}:`, error instanceof Error ? error.message : error);
        return this.finish(job, error instanceof QuestionRefused ? error.message : "the model did not answer");
      }
    }
  }

  private async modelIsFree(job: Job, until: number): Promise<boolean> {
    let freeSince = 0;
    while (Date.now() < until) {
      // It may be starting: that is not a reason to fail.
      const { running, waiting } = await load().catch(() => ({ running: 1, waiting: 0 }));
      if (running + waiting > 0) freeSince = 0;
      else if (freeSince === 0) freeSince = Date.now();
      if (freeSince > 0 && Date.now() - freeSince >= config.quietMs) return true;
      await sleep(config.lookEveryMs, undefined, { signal: job.stop.signal });
    }
    return false;
  }

  /** Null when it stepped aside. */
  private async askUntilSomeoneWaits(job: Job): Promise<Answer | null> {
    const aside = new AbortController();
    const timer = setInterval(async () => {
      const { waiting } = await load().catch(() => ({ waiting: 0 }));
      if (waiting > 0) aside.abort();
    }, config.lookEveryMs);
    try {
      return await ask(job.question!, AbortSignal.any([aside.signal, job.stop.signal]));
    } catch (error) {
      if (aside.signal.aborted && !job.stop.signal.aborted) return null;
      throw error;
    } finally {
      clearInterval(timer);
    }
  }

  private finish(job: Job, error: string | null, result?: Answer): void {
    job.status = error === null ? "done" : "failed";
    job.question = null;
    job.finishedAt = Date.now();
    if (error !== null) job.error = error;
    if (result) job.result = result;
    // Numbers only: what was asked and answered belongs to the project.
    const seconds = Math.round((job.finishedAt - job.createdAt) / 1000);
    console.log(`${job.project} ${job.status} in ${seconds}s, ${result?.input_tokens ?? 0} tokens in, ${result?.output_tokens ?? 0} out`);
  }
}
