import { Backend, type TurnResult } from "./backend.ts";
import { config } from "./config.ts";
import { textOf } from "./files.ts";
import { isGrounded } from "./grounds.ts";
import { anthropicSession } from "./providers/anthropic.ts";
import { askLocalModel, localSession } from "./providers/local.ts";
import type { Session, TurnContext, UploadedFile } from "./providers/types.ts";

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
const GIVES_UP = /(^|[^\p{L}])(مش|مو|ما|لا|لن)\s+[هب]?([اأ]?قدر|قادر|[اأ]ستطيع|يمكن(ني)?|يوجد [اأ]داة|[اأ]ملك|ينفع)|ليس لدي|\b(can't|cannot|can not|unable)\b/iu;

/** "I changed it", in the first words. Without a call to a tool that is never true. */
const CLAIMS = /^[^.؟?\n]{0,30}?(?<!(^|[^\p{L}])(لم|ما|لو|إذا|اذا)\s)(?<!\p{L})(تم|تمت|(و|لقد )?(غي[ّ]?رت|عد[ّ]?لت|حذفت|[أا]?ضفت|مسحت|نقلت|سج[ّ]?لت|[أا]?وقفت|شلت|حد[ّ]?ثت|خل[ّ]?يت|فع[ّ]?لت|[أا]نش[أا]ت|[أا]لغيت|بد[ّ]?لت)|(I('ve| have)?|has been|have been|is now|successfully) (added|changed|updated|deleted|removed|created|moved|cancel+ed|set|made))(?!\p{L})/iu;

/** Answers one question: ask the model, run the tools it asks for through the backend, repeat. */
export async function runTurn(token: string, emit: (event: TurnEvent) => void, left: AbortSignal): Promise<void> {
  const backend = new Backend(token);
  const context = await backend.context(left);
  const signal = AbortSignal.any([left, AbortSignal.timeout(context.files ? LIMIT_WITH_FILES_MS : LIMIT_MS)]);
  const result: TurnResult = { status: "failed", input_tokens: 0, output_tokens: 0, cost_usd: 0 };
  let text = "";
  let hasCalled = false;

  try {
    if (context.files) {
      result.model = config.local.model;
      text = await fillFromFiles(backend, context.files, emit, result, signal);
      emit({ type: "text", delta: text });
    }
    const session = sessionFor(context);
    result.model = session.model;

    for (let step = 1; !context.files; step++) {
      if (step > context.max_steps) throw new Error("too many steps");

      const write = (delta: string) => {
        text += delta;
        emit({ type: "text", delta });
      };
      // The first answer is held back until it is known what it is: it is short, or a call to a tool.
      const isFirst = text === "" && !hasCalled;
      const isAfterLookup = step === 2 && text === "" && hasCalled && Boolean(context.saves);
      const answer = await session.next(isFirst || isAfterLookup ? () => {} : write, signal);
      result.input_tokens += answer.inputTokens;
      result.output_tokens += answer.outputTokens;
      result.cost_usd += answer.costUsd;

      if (isFirst && answer.toolCalls.length === 0) {
        const isClaim = CLAIMS.test(answer.text);
        const onlyTalks = isClaim || GIVES_UP.test(answer.text) || !/[؟?]/.test(answer.text);
        if (step === 1 && context.insist && onlyTalks) {
          session.insist(context.insist);
          continue;
        }
        const isMadeUp = Boolean(context.facts) && !isGrounded(answer.text, context.messages.map((message) => message.content));
        if (step === 1 && isMadeUp) {
          session.insist(context.facts!.reminder);
          continue;
        }
        write(isMadeUp ? context.facts!.not_found : isClaim && context.nothing_done ? context.nothing_done : withoutIds(answer.text));
      } else if (isAfterLookup && answer.toolCalls.length === 0 && context.insist && !/[؟?]/.test(answer.text)) {
        session.insist(context.insist);
        continue;
      } else if ((isFirst || isAfterLookup) && answer.text !== "") {
        write(answer.text);
      }
      hasCalled ||= answer.toolCalls.length > 0;
      if (answer.toolCalls.length === 0) break;

      if (text !== "" && !text.endsWith("\n\n")) {
        text += "\n\n";
        emit({ type: "text", delta: "\n\n" });
      }
      const results = [];
      for (const call of answer.toolCalls) {
        emit({ type: "tool", name: call.name });
        const { card, ...output } = await backend.tool(call, signal);
        if (card) emit({ type: "card", card });
        results.push({ call, ...output });
      }
      const answers = results.map((result) => result.answer).filter((written) => written !== undefined);
      if (answers.length === results.length) {
        const delta = answers.join("\n\n");
        text += delta;
        emit({ type: "text", delta });
        break;
      }
      session.addToolResults(results);
    }

    if (text.trim() === "") throw new Error("empty answer");
    result.status = "done";
    result.text = text.trim();
  } catch (error) {
    // Only the kind of error goes to the record, never the content of the chat.
    result.error = left.aborted ? "client left" : String(error instanceof Error ? error.message : error).slice(0, 250);
    throw error;
  } finally {
    await backend.finish(result).catch((error: unknown) => console.error("finish failed:", String(error)));
  }

  emit({ type: "done" });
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
