import { Inflate, zipSync } from 'fflate'
import {
  DocxSecurityError,
  parseZipCentralDirectory,
  resolveZipQuotas,
  validateZipDirectoryEntries,
  type ZipEntryMeta,
  type ZipQuotas,
  type ZipReader,
} from './guard'

// Limit the amount of input that Inflate can expand between size checks.
const INFLATE_CHUNK_BYTES = 1024

function decodeEntry(payload: Uint8Array, entry: ZipEntryMeta): Uint8Array {
  const invalidSize = () => new DocxSecurityError(
    'zip_invalid_archive',
    `Decompressed size of "${entry.name}" differs from the central directory.`,
  )
  if (entry.compressionMethod === 0) {
    if (payload.length !== entry.uncompressedSize) throw invalidSize()
    return payload.slice()
  }
  if (entry.compressionMethod !== 8) {
    throw new DocxSecurityError('zip_invalid_archive', `Unsupported ZIP compression method ${entry.compressionMethod}.`)
  }

  const output = new Uint8Array(entry.uncompressedSize)
  let written = 0
  const inflater = new Inflate(chunk => {
    if (chunk.length > output.length - written) throw invalidSize()
    output.set(chunk, written)
    written += chunk.length
  })
  if (payload.length === 0) throw invalidSize()
  for (let offset = 0; offset < payload.length; offset += INFLATE_CHUNK_BYTES) {
    const end = Math.min(payload.length, offset + INFLATE_CHUNK_BYTES)
    inflater.push(payload.subarray(offset, end), end === payload.length)
  }
  if (written !== output.length) throw invalidSize()
  return output
}

export async function readZipWithFflate(
  bytes: Uint8Array,
  quotas?: ZipQuotas,
): Promise<Record<string, Uint8Array>> {
  const limits = resolveZipQuotas(quotas)
  const directoryEntries = parseZipCentralDirectory(bytes)
  validateZipDirectoryEntries(directoryEntries, limits)

  const out: Record<string, Uint8Array> = Object.create(null)
  try {
    for (const entry of directoryEntries) {
      if (entry.name.endsWith('/')) continue
      const start = entry.dataStartOffset
      out[entry.name] = decodeEntry(bytes.subarray(start, start + entry.compressedSize), entry)
    }
  } catch (error) {
    if (error instanceof DocxSecurityError) {
      throw error
    }
    const message = error instanceof Error ? error.message : String(error)
    throw new DocxSecurityError('zip_invalid_archive', `Failed to decompress ZIP archive: ${message}`)
  }

  return out
}

export function writeZipWithFflate(entries: Record<string, Uint8Array>): Uint8Array {
  return zipSync(entries, { level: 6 })
}

export const browserZipReader: ZipReader = {
  readEntries: readZipWithFflate,
}
