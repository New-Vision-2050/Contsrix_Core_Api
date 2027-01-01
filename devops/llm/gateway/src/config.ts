export const config = {
  port: Number(process.env.PORT ?? 8080),
  modelUrl: (process.env.MODEL_URL ?? "http://model:8080").replace(/\/$/, ""),
  // "project:sha256 of its key", with commas between them. Take a line away to close a project.
  keys: new Map(
    (process.env.GATEWAY_KEYS ?? "")
      .split(",")
      .map((entry) => entry.trim().split(":"))
      .filter((entry): entry is [string, string] => /^[0-9a-f]{64}$/.test(entry[1] ?? ""))
      .map(([project, hash]) => [hash, project]),
  ),
  jobsPerHour: Number(process.env.JOBS_PER_HOUR ?? 40),
  waitingPerProject: Number(process.env.WAITING_PER_PROJECT ?? 5),
  maxBytes: 64 * 1024,
  maxLetters: 20_000,
  maxTokens: 1_500,
  // The dashboard chat asks several times for one answer. The model counts as free after this long.
  quietMs: Number(process.env.QUIET_MS ?? 3_000),
  lookEveryMs: Number(process.env.LOOK_EVERY_MS ?? 1_000),
  giveUpMs: Number(process.env.GIVE_UP_MS ?? 20 * 60_000),
  keepMs: Number(process.env.KEEP_MS ?? 15 * 60_000),
};
