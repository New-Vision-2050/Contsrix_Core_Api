const SAYS_NO = /(^|[^\p{L}])(لا|لم|مش|ليس|ليست|مفيش|غير|بدون|no|not|none)(?![\p{L}])/iu;

/** One spelling for each word, as Words::plain in the backend. */
function plain(text: string): string {
  return text
    .toLowerCase()
    .replace(/[\u064B-\u0652\u0640]/g, "")
    .replace(/[أإآ]/g, "ا")
    .replace(/ة/g, "ه")
    .replace(/ى/g, "ي")
    .replace(/[٠-٩]/g, (digit) => String(digit.charCodeAt(0) - 0x0660));
}

/**
 * Is what the answer states written somewhere in the conversation? For an answer about a record that came
 * without a tool: an address that nobody wrote was made up. A question and a "there is none" state nothing.
 */
export function isGrounded(answer: string, conversation: string[]): boolean {
  if (/[؟?]/.test(answer)) return true;

  const known = plain(conversation.join(" "));
  // "100%, nobody was late": the "nobody" doesn't make the number true.
  if ((plain(answer).match(/\d{2,}/g) ?? []).some((number) => !known.includes(number))) return false;
  if (SAYS_NO.test(answer)) return true;

  const unknown = (plain(answer).match(/[\p{L}\p{N}]+/gu) ?? [])
    .map((word) => word.replace(/^[وف]?(بال|لل|[بلك]?ال)?(?=\p{L}{3})/u, ""))
    .filter((word) => word.length > 2 && !known.includes(word));

  return unknown.length < 2;
}
