/** Count each NDJSON request in bytes and decode only after assembling all UTF-8 fragments. */
export async function* cliLines(input: AsyncIterable<Uint8Array>, maxBytes: number): AsyncGenerator<string> {
  const parts: Uint8Array[] = []
  let size = 0
  for await (const chunk of input) {
    let start = 0
    while (start < chunk.length) {
      const newline = chunk.indexOf(10, start)
      const part = chunk.subarray(start, newline === -1 ? chunk.length : newline)
      size += part.length
      if (size > maxBytes) throw new RangeError('CLI request exceeds the byte limit.')
      if (part.length) parts.push(part)
      if (newline === -1) break
      if (size) yield Buffer.concat(parts, size).toString('utf8').trim()
      parts.length = 0
      size = 0
      start = newline + 1
    }
  }
  if (size) yield Buffer.concat(parts, size).toString('utf8').trim()
}
