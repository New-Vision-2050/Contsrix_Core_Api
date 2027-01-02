import type { ToolCall, ToolDefinition } from "./types.ts";

/** How our model writes a call. */
export const OPEN = "<tool_call>\n<function=";
const NEXT = `\n</tool_call>\n${OPEN}`;

/** Several people in one question are several calls. */
const MOST_MORE = 2;

/** What changes something, or belongs to files. All others only show. */
const NOT_TO_SHOW = new Set(["change_record", "request_leave", "fill_profiles"]);

/** The model writes this as the type when the request is for something that no tool changes. */
export const NO_TYPE = "none";

const VALUES = `object ::= "{" (pair (", " pair){0,20})? "}"
pair ::= "\\"" [a-z_]{2,40} "\\": " value
value ::= string | number | "true" | "false" | "[" string (", " string){0,20} "]"
string ::= "\\"" ([^"\\\\\\x00-\\x1F] | "\\\\" ["\\\\/n]){0,600} "\\""
number ::= "-"? [0-9]{1,12} ("." [0-9]{1,4})?
line ::= [^<\\n]{1,300}
whole ::= [0-9]{1,6}`;

type Property = { type?: string; enum?: string[] };

const quoted = (text: string) => JSON.stringify(text);
const parameter = (name: string, value: string) => `"<parameter=${name}>\\n" ${value} "\\n</parameter>\\n"`;
const valueOf = ({ type, enum: choices }: Property) =>
  choices ? `(${choices.map(quoted).join(" | ")})` : type === "integer" ? "whole" : type === "object" ? "object" : "line";

/** The start of the call for a request, and the grammar of what comes after it. */
export function startOfCall(tools: ToolDefinition[], act: string): { start: string; grammar: string } {
  const propertiesOf = (name: string) => (tools.find((tool) => tool.name === name)?.parameters.properties ?? {}) as Record<string, Property>;
  const end = `"</function>" "\\n</tool_call>"?`;

  if (act === "add" || act === "edit" || act === "delete") {
    const types = [...(propertiesOf("change_record").type?.enum ?? []), NO_TYPE];
    const name = act === "add" ? "" : parameter("name", "line");
    const values = act === "edit" ? parameter("values", "object") : `(${parameter("values", "object")})?`;
    return {
      start: `change_record>\n<parameter=action>\n${act}\n</parameter>\n<parameter=type>\n`,
      // Without a type there is nothing more to write.
      grammar: `root ::= "${NO_TYPE}" | (${types.slice(0, -1).map(quoted).join(" | ")}) "\\n</parameter>\\n" ${name} ${values} ${end}\n${VALUES}`,
    };
  }

  const parametersOf = (tool: ToolDefinition) =>
    Object.entries(propertiesOf(tool.name))
      .map(([name, property]) => {
        const written = parameter(name, valueOf(property));
        return ((tool.parameters.required ?? []) as string[]).includes(name) ? written : `(${written})?`;
      })
      .join(" ");
  const leave = tools.find((tool) => tool.name === "request_leave");
  if (act === "leave" && leave) return { start: "request_leave>\n", grammar: `root ::= ${parametersOf(leave)} ${end}\n${VALUES}` };

  const shows = tools.filter((tool) => !NOT_TO_SHOW.has(tool.name));
  const calls = shows.map((tool) => `"${tool.name}>\\n" ${parametersOf(tool)} "</function>"`);
  return { start: "", grammar: `root ::= call (${quoted(NEXT)} call){0,${MOST_MORE}} "\\n</tool_call>"?\ncall ::= ${calls.join(" | ")}\n${VALUES}` };
}

/** The calls in what the model wrote. */
export function readCalls(written: string): ToolCall[] {
  return written.split(OPEN).slice(1).flatMap((call, index) => {
    const name = call.slice(0, call.indexOf(">"));
    const given = [...call.matchAll(/<parameter=([a-z_]+)>\n(.*?)\n<\/parameter>/gs)].map(([, key, value]) => [key!, readValue(key!, value!)]);
    return call.includes("</function>") ? [{ id: `asked_${index}`, name, arguments: Object.fromEntries(given) }] : [];
  });
}

function readValue(name: string, value: string): unknown {
  if (name === "days") return Number(value);
  if (name !== "values") return value.trim();
  try {
    return JSON.parse(value);
  } catch {
    return {};
  }
}
