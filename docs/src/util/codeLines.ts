/** The line numbers of a range in the meta string of a code block, e.g. `2,4-6` of `removed={2,4-6}`. */
export function parseLines(range: string): Set<number> {
  const lines = new Set<number>();
  for (const part of range.split(",")) {
    const match = /^\s*(\d+)(?:\s*-\s*(\d+))?\s*$/.exec(part);
    if (!match) continue;
    const start = Number(match[1]);
    for (let line = start; line <= Number(match[2] ?? start); line++)
      lines.add(line);
  }
  return lines;
}
