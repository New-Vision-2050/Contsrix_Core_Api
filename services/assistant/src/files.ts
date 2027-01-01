import { execFile } from "node:child_process";
import { mkdtemp, rm, writeFile } from "node:fs/promises";
import { tmpdir } from "node:os";
import { join } from "node:path";
import { promisify } from "node:util";
import type { UploadedFile } from "./providers/types.ts";

const run = promisify(execFile);

/** A scanned page has next to no letters of its own. */
const LETTERS_OF_A_PAGE = 40;
const MAX_SCANNED_PAGES = 8;
const MAX_TEXT = 200_000;

/** The text in a file, or nothing when it can't be read. Nothing of the file stays on the disk. */
export async function textOf(file: UploadedFile, content: Uint8Array, signal: AbortSignal): Promise<string> {
  if (file.kind === "text") return tidy(decode(content));

  const folder = await mkdtemp(join(tmpdir(), "file-"));
  const path = join(folder, "file");
  try {
    await writeFile(path, content);
    switch (file.kind) {
      case "pdf":
        return tidy(await textOfPdf(path, signal));
      case "docx":
        return tidy(await textOfWord(path, signal));
      case "image":
        return tidy(await textOfImage(path, signal));
      default:
        return "";
    }
  } catch (error) {
    signal.throwIfAborted();
    console.log(`could not read a ${file.kind}:`, error instanceof Error && "code" in error ? error.code : "error");
    return "";
  } finally {
    await rm(folder, { recursive: true, force: true });
  }
}

async function textOfPdf(path: string, signal: AbortSignal): Promise<string> {
  const text = await command("pdftotext", ["-layout", "-enc", "UTF-8", path, "-"], signal);
  // There is a form feed after every page.
  const pages = text.split("\f").slice(0, -1);
  let scanned = 0;
  for (const [at, page] of pages.entries()) {
    const isScanned = lettersIn(page) < LETTERS_OF_A_PAGE;
    if (!isScanned && !TURNED_LETTERS.test(page)) continue;
    if (scanned === MAX_SCANNED_PAGES) {
      pages[at] = withLettersInOrder(page, "");
      continue;
    }
    scanned++;
    const number = String(at + 1);
    const image = `${path}-${number}`;
    await command("pdftoppm", ["-r", isScanned ? "200" : "150", "-gray", "-png", "-singlefile", "-f", number, "-l", number, path, image], signal);
    if (!isScanned) {
      pages[at] = withLettersInOrder(page, await recognise(`${image}.png`, "ara+eng", signal));
      continue;
    }
    const read = await textOfImage(`${image}.png`, signal);
    if (lettersIn(read) > lettersIn(page)) pages[at] = read;
  }
  return pages.join("\n");
}

/** Lam and alef are one sign in a PDF, and come out in the wrong order: المؤهالت for المؤهلات. */
const TURNED_LETTERS = /ا[أإآا]ل|[\u0621-\u064a]ال/;

/** Many real words have an alef before a lam, so a word is changed only to one that is seen on the page. */
export function withLettersInOrder(text: string, seen: string): string {
  const words = new Set(tidy(seen).match(/[\u0621-\u064a]+/g));
  return text.normalize("NFKC").replace(/[\u0621-\u064a]+/g, (word) => {
    if (words.has(word)) return word;
    // These never stand in a real word.
    const sure = word.replace(/ا([أإآا])ل/g, "ال$1");
    if (words.has(sure)) return sure;
    const places = [...sure.matchAll(/(?<=.)ال/g)].map((match) => match.index).slice(0, 4);
    for (let choice = 1; choice < 2 ** places.length; choice++) {
      const letters = [...sure];
      places.forEach((place, at) => {
        if (choice & (1 << at)) [letters[place], letters[place + 1]] = ["ل", "ا"];
      });
      if (words.has(letters.join(""))) return letters.join("");
    }
    return sure;
  });
}

async function textOfImage(path: string, signal: AbortSignal): Promise<string> {
  const text = await recognise(path, "ara+eng", signal);
  // Next to Arabic, the groups of a long number are read from the wrong side.
  const latin = await recognise(path, "eng", signal);
  const ibans = [...latin.matchAll(/\b[A-Z]{2}\d{2}(?: ?[A-Z\d]{4}){3,7}(?: ?[A-Z\d]{1,3})?\b/g)].map(([iban]) => iban).filter(isIban);
  return ibans.length === 0 ? text : `${text.replace(/\d{1,4}(?: \d{1,4}){3,}/g, "")}\nIBAN: ${ibans.join("\nIBAN: ")}`;
}

/** --psm 1 also turns a picture that was taken sideways. */
function recognise(path: string, languages: string, signal: AbortSignal): Promise<string> {
  return command("tesseract", [path, "stdout", "-l", languages, "--psm", "1"], signal);
}

/** Its first digits are a sum of the others. */
export function isIban(text: string): boolean {
  const iban = text.replaceAll(" ", "");
  const digits = (iban.slice(4) + iban.slice(0, 4)).replace(/[A-Z]/g, (letter) => String(letter.charCodeAt(0) - 55));
  return /^\d+$/.test(digits) && BigInt(digits) % 97n === 1n;
}

async function textOfWord(path: string, signal: AbortSignal): Promise<string> {
  const xml = await command("unzip", ["-p", path, "word/document.xml"], signal);
  return xml
    .replace(/<w:instrText[^>]*>.*?<\/w:instrText>/gs, "")
    .replace(/<\/w:p>(?=(?:<[^>]+>)*<\/w:tc>)/g, "")
    .replace(/<\/w:tc>/g, "  ")
    .replace(/<w:tab\/>/g, "  ")
    .replace(/<\/w:p>|<\/w:tr>|<w:br[^>]*>/g, "\n")
    .replace(/<[^>]+>/g, "")
    .replace(/&#(x?)([0-9a-f]+);/gi, (_, hex: string, code: string) => String.fromCodePoint(Math.min(parseInt(code, hex ? 16 : 10), 0xffff)))
    .replace(/&lt;/g, "<").replace(/&gt;/g, ">").replace(/&quot;/g, '"').replace(/&apos;/g, "'").replace(/&amp;/g, "&");
}

async function command(name: string, options: string[], signal: AbortSignal): Promise<string> {
  const { stdout } = await run(name, options, {
    signal,
    timeout: 90_000,
    killSignal: "SIGKILL",
    maxBuffer: 20 * 1024 * 1024,
    // One file must not take the processor from the other questions.
    env: { PATH: process.env.PATH, TESSDATA_PREFIX: process.env.TESSDATA_PREFIX, OMP_THREAD_LIMIT: "1" },
  });
  return stdout;
}

function decode(content: Uint8Array): string {
  try {
    return new TextDecoder("utf-8", { fatal: true }).decode(content);
  } catch {
    return new TextDecoder("windows-1256").decode(content);
  }
}

const lettersIn = (text: string) => text.match(/[\p{L}\p{N}]/gu)?.length ?? 0;

/** PDFs write Arabic with the shapes of the letters, and with marks for its direction. */
function tidy(text: string): string {
  return text
    .normalize("NFKC")
    .replace(/[\u200b-\u200f\u202a-\u202e\u2066-\u2069\ufeff\u0640]/g, "")
    .replace(/ ،(?=\S)/g, "، ")
    .replace(/[^\S\n]{3,}/g, "  ")
    .replace(/[^\S\n]+\n/g, "\n")
    .replace(/\n{3,}/g, "\n\n")
    .trim()
    .slice(0, MAX_TEXT);
}
