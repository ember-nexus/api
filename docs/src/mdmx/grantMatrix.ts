/**
 * Shared by `GrantMatrix.astro` and its markdown twin: turns the rows of the e2e grant matrix
 * (`tests/Recordings/security/grant-matrix.json`) into table cells.
 */
export interface GrantMatrixHold {
  access: string;
  path: "direct" | "group" | "owner" | "member";
  conditional: boolean;
}

export interface GrantMatrixCell {
  name: string;
  request: { type: string; data?: Record<string, unknown> };
  giverHolds: GrantMatrixHold[];
  recipientKind: "user" | "group";
  recipientAccess: string[];
  targetKind: string;
  expectedStatus: number;
}

export interface GrantMatrix {
  cells: GrantMatrixCell[];
}

/** A piece of text of a table cell; pieces with `code` set are rendered in monospace. */
export interface Segment {
  text: string;
  code?: boolean;
}

export function describeHolds(cell: GrantMatrixCell): Segment[] {
  if (cell.giverHolds.length === 0) {
    return [{ text: "read access only" }];
  }
  const segments: Segment[] = [];
  cell.giverHolds.forEach((hold, index) => {
    if (index > 0) segments.push({ text: ", " });
    if (hold.path === "owner") {
      segments.push({ text: "ownership" });
      return;
    }
    if (hold.path === "member") {
      segments.push({ text: "membership only" });
      return;
    }
    segments.push({ text: hold.access, code: true });
    const suffix = `${hold.conditional ? " (conditional)" : ""}${hold.path === "group" ? " through a group" : ""}`;
    if (suffix) segments.push({ text: suffix });
  });
  return segments;
}

export function describeRequest(cell: GrantMatrixCell): Segment[] {
  const segments: Segment[] = [{ text: cell.request.type, code: true }];
  if (cell.request.data) {
    segments.push({ text: " with condition " });
    Object.keys(cell.request.data).forEach((key, index) => {
      if (index > 0) segments.push({ text: ", " });
      segments.push({ text: key, code: true });
    });
  }
  segments.push({ text: ` to a ${cell.recipientKind}` });
  return segments;
}

/** Allowed requests get a check mark, everything else a minus; the status code follows in parentheses. */
export function isAllowed(cell: GrantMatrixCell): boolean {
  return cell.expectedStatus >= 200 && cell.expectedStatus < 300;
}

export function filterCells(
  matrix: GrantMatrix,
  types?: string[],
): GrantMatrixCell[] {
  return types
    ? matrix.cells.filter((cell) => types.includes(cell.request.type))
    : matrix.cells;
}
