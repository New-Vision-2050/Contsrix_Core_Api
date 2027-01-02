import { Backend, type TurnResult } from "./backend.ts";
import { config } from "./config.ts";
import { textOf } from "./files.ts";
import { inventsNumbers, isGrounded } from "./grounds.ts";
import { anthropicSession } from "./providers/anthropic.ts";
import { askLocalModel, callLocally, localSession, understandLocally } from "./providers/local.ts";
import type { Guard, Request, Session, TurnContext, UploadedFile } from "./providers/types.ts";

export type TurnEvent =
  | { type: "text"; delta: string }
  | { type: "tool"; name: string }
  | { type: "card"; card: unknown }
  | { type: "done" }
  | { type: "error"; code: "expired" | "failed" };

function sessionFor(context: TurnContext): Session {
  return context.provider === "anthropic" ? anthropicSession(context) : localSession(context);
}

/** An answer takes up to a few minutes, and files with many pages take longer. */
const LIMIT_MS = 280_000;
const LIMIT_WITH_FILES_MS = 1_500_000;

/** "I can't add folders": a small model says so now and then about things that it can do. */
const GIVES_UP = /(^|[^\p{L}])(مش|مو|ما|لا|لن)\s+[هب]?([اأ]?قدر|قادر|[اأ]ستطيع|ي?مكن(ني)?|ممكن|يوجد [اأ]داة|[اأ]ملك|ينفع)|ليس لدي|\b(can't|cannot|can not|unable)\b/iu;

/** "I changed it", in the first words. Without a call to a tool that is never true. */
const CLAIMS = /^[^.؟?\n]{0,30}?(?<!(^|[^\p{L}])(لم|ما|لو|إذا|اذا)\s)(?<!\p{L})(تم|تمت|(و|لقد )?(غي[ّ]?رت|عد[ّ]?لت|حذفت|[أا]?ضفت|مسحت|نقلت|سج[ّ]?لت|[أا]?وقفت|شلت|حد[ّ]?ثت|خل[ّ]?يت|فع[ّ]?لت|[أا]نش[أا]ت|[أا]لغيت|بد[ّ]?لت)|(I('ve| have)?|has been|have been|is now|successfully) (added|changed|updated|deleted|removed|created|moved|cancel+ed|set|made))(?!\p{L})/iu;

/** A call written as text. Nobody runs it. */
const WRITES_CALL = /^\s*(show|add|edit|delete|leave|none): |\b(change_record|request_leave|find_records|(search|get)_[a-z_]+)\b|\{\s*"/;

/** It was asked for an answer, and wrote which requests are in the message. */
const LISTS_REQUESTS = /^\s*(show|add|edit|delete|leave): /;

/** Tools that change something. All others only show. */
const CHANGES = new Set(["change_record", "request_leave"]);

/** So much of an answer is held back, to see what it claims before anyone reads it. */
const HELD = 60;

type Turn = {
  backend: Backend;
  context: TurnContext;
  signal: AbortSignal;
  result: TurnResult;
  emit: (event: TurnEvent) => void;
  /** All that the user has read so far. */
  text: string;
};

/** Answers one message. It may hold more than one request, and then each gets its own answer. */
export async function runTurn(token: string, emit: (event: TurnEvent) => void, left: AbortSignal): Promise<void> {
  const backend = new Backend(token);
  const context = await backend.context(left);
  const signal = AbortSignal.any([left, AbortSignal.timeout(context.files ? LIMIT_WITH_FILES_MS : LIMIT_MS)]);
  const result: TurnResult = { status: "failed", input_tokens: 0, output_tokens: 0, cost_usd: 0 };
  const turn: Turn = { backend, context, signal, result, emit, text: "" };

  try {
    if (context.files) {
      result.model = config.local.model;
      write(turn, await fillFromFiles(backend, context.files, emit, result, signal));
    } else {
      const requests = context.understand?.when === "first" ? await understand(turn) : [];
      if (requests.length > 0) await answerEach(turn, requests);
      else await answer(turn, null, context.understand?.when === "unsure");
    }

    if (turn.text.trim() === "") throw new Error("empty answer");
    result.status = "done";
    result.text = turn.text.trim();
  } catch (error) {
    // Only the kind of error goes to the record, never the content of the chat.
    result.error = left.aborted ? "client left" : String(error instanceof Error ? error.message : error).slice(0, 250);
    throw error;
  } finally {
    await backend.finish(result).catch((error: unknown) => console.error("finish failed:", String(error)));
  }

  emit({ type: "done" });
}

function write(turn: Turn, delta: string): void {
  turn.text += delta;
  turn.emit({ type: "text", delta });
}

/** Puts an empty line between what was written and what comes next. */
function separate(turn: Turn): void {
  if (turn.text !== "" && !turn.text.endsWith("\n\n")) write(turn, "\n\n");
}

/** Which requests are in the message, in the model's words. The backend keeps those that the user wrote. */
async function understand({ backend, context, signal, result }: Turn): Promise<Request[]> {
  const answer = await understandLocally(context, context.understand!, signal);
  result.input_tokens += answer.inputTokens;
  result.output_tokens += answer.outputTokens;
  return answer.isCut ? [] : backend.understood(answer.value, signal);
}

async function answerEach(turn: Turn, requests: Request[]): Promise<void> {
  for (const request of requests) {
    separate(turn);
    if (!(await callFor(turn, request))) await answer(turn, request, false);
  }
}

/** Does what one request needs in one go. False when that gave no answer, and nothing was written yet. */
async function callFor(turn: Turn, request: { message: string; asked: Request["asked"] | null }): Promise<boolean> {
  const { backend, context, signal, result, emit } = turn;
  const { calls, inputTokens, outputTokens } = await callLocally(context, request, signal);
  result.input_tokens += inputTokens;
  result.output_tokens += outputTokens;
  const answers = [];
  for (const call of calls) {
    emit({ type: "tool", name: call.name });
    const { card, answer } = await backend.tool(call, signal, request.asked ? { ...request.asked, is_first: false } : undefined);
    if (card) emit({ type: "card", card });
    if (answer !== undefined) answers.push(answer);
  }
  if (answers.length > 0) write(turn, answers.join("\n\n"));
  return answers.length > 0;
}

/**
 * Asks the model, runs the tools it asks for through the backend, and repeats.
 *
 * @param request  one of several, or null for the message as it is
 * @param mayDoubt  look at the message again when the model does nothing with it, or only looks something up
 */
async function answer(turn: Turn, request: Request | null, mayDoubt: boolean): Promise<void> {
  const { backend, context, signal, result } = turn;
  const guard: Guard = request ?? context;
  const messages = request === null ? context.messages : [...context.messages.slice(0, -1), { role: "user" as const, content: request.message }];
  const session = sessionFor({ ...context, messages });
  result.model = session.model;
  let hasWritten = false;
  let hasCalled = false;
  const say = (delta: string) => {
    if (delta === "") return;
    hasWritten = true;
    write(turn, delta);
  };

  for (let step = 1; ; step++) {
    if (step > context.max_steps) throw new Error("too many steps");

    // The first answer is held back until it is known what it is: it is short, or a call to a tool.
    const isFirst = !hasWritten && !hasCalled;
    const isAfterLookup = step === 2 && !hasWritten && hasCalled && Boolean(guard.saves);
    const isHeld = isFirst || isAfterLookup;
    const honest = honestly(say, guard.nothing_done);
    const reply = await session.next(isHeld ? () => {} : honest.write, signal);
    result.input_tokens += reply.inputTokens;
    result.output_tokens += reply.outputTokens;
    result.cost_usd += reply.costUsd;
    const onlyTalks = reply.toolCalls.length === 0;

    if (isFirst && mayDoubt && (onlyTalks || (context.understand!.looks && !reply.toolCalls.some((call) => CHANGES.has(call.name))))) {
      const requests = await understand(turn);
      // To look it up was right when that is all that was asked for.
      const isRight = requests.length === 0 || (!onlyTalks && requests.length === 1 && requests[0]!.asked.do === "show");
      if (!isRight) return answerEach(turn, requests);
    }

    if (isFirst && onlyTalks && request === null && context.understand && LISTS_REQUESTS.test(reply.text)) {
      const requests = await backend.understood(reply.text, signal);
      if (requests.length > 0) return answerEach(turn, requests);
    }

    if (isFirst && onlyTalks) {
      const isClaim = CLAIMS.test(reply.text);
      const says = isClaim || GIVES_UP.test(reply.text) || !/[؟?]/.test(reply.text);
      if (step === 1 && guard.insist && (says || request !== null)) {
        session.insist(guard.insist);
        continue;
      }
      const said = messages.map((message) => message.content);
      const isMadeUp = Boolean(guard.facts) && !isGrounded(reply.text, said);
      // It writes the call out, or gives a number, and looked nothing up.
      const isNonsense = Boolean(guard.not_found) && (WRITES_CALL.test(reply.text) || inventsNumbers(reply.text, said));
      if (step === 1 && guard.facts && (isMadeUp || isNonsense)) {
        // What it is about is in the records, so a lookup is all it may do.
        if (request === null && context.provider === "local" && (await callFor(turn, { message: said.at(-1)!, asked: null }))) return;
        session.insist(guard.facts.reminder);
        continue;
      }
      say(isMadeUp ? guard.facts!.not_found : isNonsense ? guard.not_found! : isClaim && guard.nothing_done ? guard.nothing_done : withoutIds(reply.text));
    } else if (isAfterLookup && onlyTalks && guard.insist && (request !== null || !/[؟?]/.test(reply.text))) {
      session.insist(guard.insist);
      continue;
    } else if (isHeld && onlyTalks) {
      // What it says before a call is no answer, and at times the call once more.
      honest.write(reply.text);
    }
    honest.end();
    hasCalled ||= !onlyTalks;
    if (onlyTalks) return;

    separate(turn);
    const results = [];
    for (const call of reply.toolCalls) {
      turn.emit({ type: "tool", name: call.name });
      const { card, ...output } = await backend.tool(call, signal, request === null ? undefined : { ...request.asked, is_first: step === 1 });
      if (card) turn.emit({ type: "card", card });
      results.push({ call, ...output });
    }
    const answers = results.map((result) => result.answer).filter((written) => written !== undefined);
    if (answers.length === results.length) return say(answers.join("\n\n"));
    session.addToolResults(results);
  }
}

/** Lets an answer through as it comes, unless it starts by saying that something was changed. */
function honestly(say: (text: string) => void, instead: string | null | undefined) {
  let held: string | null = instead ? "" : null;
  let isClaim = false;
  const decide = () => {
    isClaim = CLAIMS.test(held!);
    say(isClaim ? instead! : held!);
    held = null;
  };
  return {
    write(delta: string): void {
      if (held === null) {
        if (!isClaim) say(delta);
        return;
      }
      held += delta;
      if (held.length >= HELD) decide();
    },
    end(): void {
      if (held !== null && held !== "") decide();
    },
  };
}

/** "Contracts (project_contractor)": the name of a kind is for the model only. */
const withoutIds = (text: string) => text.replace(/\s*\([a-z]+(?:_[a-z]+)+\)/g, "");

/** Always the same steps: the model only copies what is written, and the backend makes the card of it. */
async function fillFromFiles(
  backend: Backend,
  files: UploadedFile[],
  emit: (event: TurnEvent) => void,
  result: TurnResult,
  signal: AbortSignal,
): Promise<string> {
  emit({ type: "tool", name: "read_files" });
  const texts: Record<string, string> = {};
  for (const file of files) {
    if (file.kind !== "table") texts[file.id] = await textOf(file, await backend.file(file.id, signal), signal);
  }

  const asks = await backend.read(texts, signal);
  if (asks.length > 0) emit({ type: "tool", name: "understand_files" });
  const answers: Record<string, unknown> = {};
  let isCut = false;
  for (const ask of asks) {
    const answer = await askLocalModel(ask, signal);
    answers[ask.id] = answer.value;
    isCut ||= answer.isCut;
    result.input_tokens += answer.inputTokens;
    result.output_tokens += answer.outputTokens;
  }

  emit({ type: "tool", name: "fill_profiles" });
  const { card, answer, content } = await backend.fill(answers, isCut, signal);
  if (card) emit({ type: "card", card });
  if (answer === undefined) throw new Error(`no answer about the files: ${content.slice(0, 100)}`);
  return answer;
}
