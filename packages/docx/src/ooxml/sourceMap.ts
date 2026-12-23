/**
 * Private UTF-16 source map for DOCX OOXML parts (DO04).
 *
 * Ranges are half-open `[start, end)` UTF-16 code unit offsets into the ORIGINAL
 * decoded UTF-8 XML string BEFORE any CRLF normalization. They must never be
 * confused with UTF-8 byte offsets or sent to TipTap / Yjs.
 */

export interface SourceMapRangeUtf16 {
  start: number
  end: number
}

export interface SourceMapFragment {
  blockId: string
  ordinal: number
  rangeUtf16: SourceMapRangeUtf16
  semanticDigest: string
  relIds: string[]
  markKey?: string
  regionType?: string
}

export interface SourceMapPart {
  name: string
  digest: string
  fragments: SourceMapFragment[]
}

export interface DocxSourceMap {
  sourceDigest: string
  revisionId: string
  encoding: 'utf-8'
  parts: SourceMapPart[]
}

export interface ScannedFragmentInput {
  blockId: string
  ordinal: number
  rangeUtf16: SourceMapRangeUtf16
  semanticDigest: string
  relIds?: string[]
  markKey?: string
  regionType?: string
}

export class SourceMapError extends Error {
  readonly code: string

  constructor(code: string, message: string) {
    super(message)
    this.name = 'SourceMapError'
    this.code = code
  }
}

const SHA256_K = new Uint32Array([
  0x428a2f98, 0x71374491, 0xb5c0fbcf, 0xe9b5dba5, 0x3956c25b, 0x59f111f1, 0x923f82a4, 0xab1c5ed5,
  0xd807aa98, 0x12835b01, 0x243185be, 0x550c7dc3, 0x72be5d74, 0x80deb1fe, 0x9bdc06a7, 0xc19bf174,
  0xe49b69c1, 0xefbe4786, 0x0fc19dc6, 0x240ca1cc, 0x2de92c6f, 0x4a7484aa, 0x5cb0a9dc, 0x76f988da,
  0x983e5152, 0xa831c66d, 0xb00327c8, 0xbf597fc7, 0xc6e00bf3, 0xd5a79147, 0x06ca6351, 0x14292967,
  0x27b70a85, 0x2e1b2138, 0x4d2c6dfc, 0x53380d13, 0x650a7354, 0x766a0abb, 0x81c2c92e, 0x92722c85,
  0xa2bfe8a1, 0xa81a664b, 0xc24b8b70, 0xc76c51a3, 0xd192e819, 0xd6990624, 0xf40e3585, 0x106aa070,
  0x19a4c116, 0x1e376c08, 0x2748774c, 0x34b0bcb5, 0x391c0cb3, 0x4ed8aa4a, 0x5b9cca4f, 0x682e6ff3,
  0x748f82ee, 0x78a5636f, 0x84c87814, 0x8cc70208, 0x90befffa, 0xa4506ceb, 0xbef9a3f7, 0xc67178f2,
])

function rotr(x: number, n: number): number {
  return (x >>> n) | (x << (32 - n))
}

/**
 * Isomorphic pure-JS SHA-256 hex digest (lowercase 64 chars).
 */
export function computeSha256Hex(input: string | Uint8Array): string {
  const bytes = typeof input === 'string' ? new TextEncoder().encode(input) : input
  const bitLen = bytes.length * 8
  const paddedLen = Math.ceil((bytes.length + 9) / 64) * 64
  const padded = new Uint8Array(paddedLen)
  padded.set(bytes)
  padded[bytes.length] = 0x80

  const view = new DataView(padded.buffer)
  const highBits = Math.floor(bitLen / 0x100000000)
  const lowBits = bitLen >>> 0
  view.setUint32(paddedLen - 8, highBits, false)
  view.setUint32(paddedLen - 4, lowBits, false)

  let h0 = 0x6a09e667
  let h1 = 0xbb67ae85
  let h2 = 0x3c6ef372
  let h3 = 0xa54ff53a
  let h4 = 0x510e527f
  let h5 = 0x9b05688c
  let h6 = 0x1f83d9ab
  let h7 = 0x5be0cd19

  const w = new Uint32Array(64)
  for (let offset = 0; offset < paddedLen; offset += 64) {
    for (let i = 0; i < 16; i++) {
      w[i] = view.getUint32(offset + i * 4, false)
    }
    for (let i = 16; i < 64; i++) {
      const s0 = rotr(w[i - 15], 7) ^ rotr(w[i - 15], 18) ^ (w[i - 15] >>> 3)
      const s1 = rotr(w[i - 2], 17) ^ rotr(w[i - 2], 19) ^ (w[i - 2] >>> 10)
      w[i] = (w[i - 16] + s0 + w[i - 7] + s1) >>> 0
    }

    let a = h0
    let b = h1
    let c = h2
    let d = h3
    let e = h4
    let f = h5
    let g = h6
    let h = h7

    for (let i = 0; i < 64; i++) {
      const S1 = rotr(e, 6) ^ rotr(e, 11) ^ rotr(e, 25)
      const ch = (e & f) ^ (~e & g)
      const temp1 = (h + S1 + ch + SHA256_K[i] + w[i]) >>> 0
      const S0 = rotr(a, 2) ^ rotr(a, 13) ^ rotr(a, 22)
      const maj = (a & b) ^ (a & c) ^ (b & c)
      const temp2 = (S0 + maj) >>> 0

      h = g
      g = f
      f = e
      e = (d + temp1) >>> 0
      d = c
      c = b
      b = a
      a = (temp1 + temp2) >>> 0
    }

    h0 = (h0 + a) >>> 0
    h1 = (h1 + b) >>> 0
    h2 = (h2 + c) >>> 0
    h3 = (h3 + d) >>> 0
    h4 = (h4 + e) >>> 0
    h5 = (h5 + f) >>> 0
    h6 = (h6 + g) >>> 0
    h7 = (h7 + h) >>> 0
  }

  return [h0, h1, h2, h3, h4, h5, h6, h7]
    .map((n) => n.toString(16).padStart(8, '0'))
    .join('')
}

/**
 * Strict UTF-8 decode preserving CRLF and all code units exactly.
 */
export function decodeXmlPartUtf8Strict(bytes: Uint8Array): string {
  const decoder = new TextDecoder('utf-8', { fatal: true })
  return decoder.decode(bytes)
}

/**
 * Scans top-level `<w:p>` elements inside `<w:body>` and returns half-open
 * UTF-16 code unit ranges relative to the ORIGINAL decoded XML string
 * (without CRLF normalization). Correctly skips XML comments (`<!-- ... -->`).
 */
export function scanBodyParagraphRangesUtf16(xml: string): SourceMapRangeUtf16[] {
  const bodyOpenRe = /<w:body(?:\s[^>]*)?>/
  const bodyMatch = bodyOpenRe.exec(xml)
  if (!bodyMatch) {
    return []
  }

  const bodyStart = bodyMatch.index + bodyMatch[0].length
  const bodyCloseIdx = xml.indexOf('</w:body>', bodyStart)
  const bodyEnd = bodyCloseIdx === -1 ? xml.length : bodyCloseIdx

  const ranges: SourceMapRangeUtf16[] = []
  let pos = bodyStart
  let depth = 0
  let pStart = -1

  while (pos < bodyEnd) {
    const lt = xml.indexOf('<', pos)
    if (lt === -1 || lt >= bodyEnd) {
      break
    }

    // Skip XML comments <!-- ... -->
    if (xml.startsWith('<!--', lt)) {
      const commentEnd = xml.indexOf('-->', lt + 4)
      if (commentEnd === -1) {
        throw new SourceMapError('unterminated_comment', 'Unterminated XML comment in body.')
      }
      pos = commentEnd + 3
      continue
    }

    // Skip CDATA <![CDATA[ ... ]]>
    if (xml.startsWith('<![CDATA[', lt)) {
      const cdataEnd = xml.indexOf(']]>', lt + 9)
      if (cdataEnd === -1) {
        throw new SourceMapError('unterminated_cdata', 'Unterminated CDATA section in body.')
      }
      pos = cdataEnd + 3
      continue
    }

    // Skip processing instructions <? ... ?>
    if (xml.startsWith('<?', lt)) {
      const piEnd = xml.indexOf('?>', lt + 2)
      if (piEnd === -1) {
        throw new SourceMapError('unterminated_pi', 'Unterminated processing instruction in body.')
      }
      pos = piEnd + 2
      continue
    }

    const gt = xml.indexOf('>', lt + 1)
    if (gt === -1 || gt >= bodyEnd) {
      throw new SourceMapError('unterminated_tag', 'Unterminated XML tag in body.')
    }

    const tagContent = xml.slice(lt + 1, gt)
    const isClosing = tagContent.startsWith('/')
    const isSelfClosing = tagContent.endsWith('/')
    const tagNameRaw = isClosing ? tagContent.slice(1).trim() : tagContent.trim()
    const tagName = tagNameRaw.split(/[\s/]/)[0]

    if (tagName === 'w:p') {
      if (isSelfClosing) {
        if (depth === 0) {
          ranges.push({ start: lt, end: gt + 1 })
        }
      } else if (isClosing) {
        depth -= 1
        if (depth === 0 && pStart !== -1) {
          ranges.push({ start: pStart, end: gt + 1 })
          pStart = -1
        }
      } else {
        if (depth === 0) {
          pStart = lt
        }
        depth += 1
      }
    }

    pos = gt + 1
  }

  return ranges
}

export function extractRelIdsFromXmlSlice(xmlSlice: string): string[] {
  const ids = new Set<string>()
  const re = /\br:(?:id|embed|link)\s*=\s*"([^"]+)"/g
  let m: RegExpExecArray | null
  while ((m = re.exec(xmlSlice)) !== null) {
    ids.add(m[1])
  }
  return Array.from(ids).sort()
}

export function validateSourceMapRanges(xml: string, fragments: SourceMapFragment[]): void {
  const len = xml.length
  const seenIds = new Set<string>()
  let prevEnd = 0

  for (const frag of fragments) {
    if (seenIds.has(frag.blockId)) {
      throw new SourceMapError('duplicate_block_id', `Duplicate blockId "${frag.blockId}" in source map.`)
    }
    seenIds.add(frag.blockId)

    const { start, end } = frag.rangeUtf16
    if (!Number.isInteger(start) || !Number.isInteger(end) || start < 0 || end <= start || end > len) {
      throw new SourceMapError(
        'invalid_range_utf16',
        `Invalid UTF-16 range [${start}, ${end}) for blockId "${frag.blockId}" (length ${len}).`,
      )
    }
    if (start < prevEnd) {
      throw new SourceMapError(
        'overlapping_range_utf16',
        `Overlapping UTF-16 range [${start}, ${end}) for blockId "${frag.blockId}".`,
      )
    }
    prevEnd = end
  }
}

export function buildSourceMapPart(
  name: string,
  originalBytes: Uint8Array,
  fragments: ScannedFragmentInput[],
): SourceMapPart {
  const xml = decodeXmlPartUtf8Strict(originalBytes)
  const digest = computeSha256Hex(originalBytes)
  const normalized: SourceMapFragment[] = fragments.map((f) => ({
    blockId: f.blockId,
    ordinal: f.ordinal,
    rangeUtf16: { start: f.rangeUtf16.start, end: f.rangeUtf16.end },
    semanticDigest: f.semanticDigest,
    relIds: [...(f.relIds ?? [])].sort(),
    ...(f.markKey !== undefined ? { markKey: f.markKey } : {}),
    ...(f.regionType !== undefined ? { regionType: f.regionType } : {}),
  }))

  validateSourceMapRanges(xml, normalized)

  return {
    name,
    digest,
    fragments: normalized,
  }
}

export function createDocxSourceMap(options: {
  sourceBytes: Uint8Array
  revisionId: string
  parts: SourceMapPart[]
}): DocxSourceMap {
  return {
    sourceDigest: computeSha256Hex(options.sourceBytes),
    revisionId: options.revisionId,
    encoding: 'utf-8',
    parts: options.parts,
  }
}

/**
 * Reconstructs the exact original UTF-8 bytes of a part by slicing the
 * original decoded XML string at the given fragment ranges and preserving
 * all inter-fragment gaps verbatim (including emoji, XML comments, CRLF).
 */
export function reconstructPartBytesFromSlices(
  originalXml: string,
  fragments: SourceMapFragment[],
): Uint8Array {
  validateSourceMapRanges(originalXml, fragments)
  let out = ''
  let cursor = 0
  for (const frag of fragments) {
    out += originalXml.slice(cursor, frag.rangeUtf16.start)
    out += originalXml.slice(frag.rangeUtf16.start, frag.rangeUtf16.end)
    cursor = frag.rangeUtf16.end
  }
  out += originalXml.slice(cursor)
  return new TextEncoder().encode(out)
}
