/**
 * What the hover (`src/component/hints.ts`) shows for a part of the code. Hints are made while the site is built, and
 * travel in the attribute `data-hint`. The code itself is not marked: it stays calm until the reader points at it.
 */
export type Hint = CodeHint | EndpointHint | StatusHint;

export interface CodeHint {
  type: "code";
  /** The formatted code, without the escapes of JSON. */
  code: string;
  /** The highlighted lines, in the markup of Expressive Code. */
  html: string;
  label: string;
}

export interface EndpointHint {
  type: "endpoint";
  href: string;
  method: string;
  name: string;
  url: string;
}

export interface StatusHint {
  type: "status";
  /** Page with the details of an error. */
  href?: string;
  name: string;
  status: number;
  text: string;
}
