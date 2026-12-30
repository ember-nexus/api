import type { StatusHint } from "./hints.ts";

const ERROR = "/api/get-error-";

/** The status codes which the API answers with: name, meaning in one sentence, and the page of the error. */
const STATUS: Record<number, [name: string, text: string, page?: string]> = {
  200: ["OK", "It worked, the response holds what you asked for."],
  201: [
    "Created",
    "It worked. The header Location holds the id of what was created.",
  ],
  202: ["Accepted", "The API works on it, the result is not ready yet."],
  204: ["No Content", "It worked, there is nothing to show."],
  206: [
    "Partial Content",
    "It worked, the response is the part of the file you asked for.",
  ],
  207: ["Multi-Status", "The response holds a status for each element."],
  304: ["Not Modified", "Nothing changed, use the copy you already have."],
  400: [
    "Bad Request",
    "Something in the request is missing or wrong. Read detail in the response.",
    "400-bad-content",
  ],
  401: [
    "Unauthorized",
    "The token or the password is missing or wrong.",
    "401-unauthorized",
  ],
  403: ["Forbidden", "You are not allowed to do this.", "403-forbidden"],
  404: [
    "Not Found",
    "It does not exist, or you may not see it.",
    "404-not-found",
  ],
  405: [
    "Method Not Allowed",
    "This address does not support the method, e.g. PUT.",
    "405-method-not-allowed",
  ],
  408: ["Request Timeout", "The request took too long.", "408-request-timeout"],
  409: [
    "Conflict",
    "The request does not fit to what is already stored.",
    "409-conflict",
  ],
  410: ["Gone", "It existed, but is gone for good.", "410-gone"],
  412: [
    "Precondition Failed",
    "The element is not in the state which the request asked for.",
    "412-precondition-failed",
  ],
  415: [
    "Unsupported Media Type",
    "The API can not read this format. Check the header Content-Type.",
    "415-unsupported-media-type",
  ],
  416: [
    "Range Not Satisfiable",
    "The file does not have the part you asked for.",
    "416-range-not-satisfiable",
  ],
  422: [
    "Unprocessable Content",
    "The request is readable, but its content can not be used.",
    "422-unprocessable-content",
  ],
  423: ["Locked", "The element is locked, try again later.", "423-locked"],
  424: [
    "Failed Dependency",
    "Not done, because another part of the request failed.",
    "424-failed-dependency",
  ],
  429: ["Too Many Requests", "You sent too many requests, wait a moment."],
  500: [
    "Internal Server Error",
    "The API has a problem, its log tells more.",
    "500-internal-server-error",
  ],
  501: [
    "Not Implemented",
    "The API can not do this yet.",
    "501-not-implemented",
  ],
  502: [
    "Bad Gateway",
    "A service behind the API answered with an error.",
    "502-bad-gateway",
  ],
  503: [
    "Service Unavailable",
    "The API can not answer right now, try again later.",
    "503-service-unavailable",
  ],
};

export function statusHint(status: number): StatusHint | null {
  if (!(status in STATUS)) return null;
  const [name, text, page] = STATUS[status];
  return {
    type: "status",
    ...(page ? { href: ERROR + page } : {}),
    name,
    status,
    text,
  };
}

/** Reads inline code like `404` and `404 Not Found`. Other text after the number means that it is no status. */
export function parseStatus(code: string): StatusHint | null {
  const match = /^([1-5]\d\d)(?: (.+))?$/.exec(code.trim());
  const hint = match ? statusHint(Number(match[1])) : null;
  if (!match?.[2]) return hint;
  return hint?.name.toLowerCase() === match[2].toLowerCase() ? hint : null;
}
