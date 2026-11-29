import { strToU8, zipSync } from 'fflate'
import { afterEach, expect, it, vi } from 'vitest'
import { readZipWithFflate } from '../src/zip/browserZip'
import * as guard from '../src/zip/guard'

afterEach(() => vi.restoreAllMocks())

it.each([0, 6] as const)('checks emitted bytes against directory metadata (level %i)', async (level) => {
  const archive = zipSync({ 'note.txt': strToU8('hello') }, { level })
  const entries = guard.parseZipCentralDirectory(archive)
  vi.spyOn(guard, 'parseZipCentralDirectory').mockReturnValue(
    entries.map(entry => ({ ...entry, uncompressedSize: 4 })),
  )

  await expect(readZipWithFflate(archive)).rejects.toMatchObject({ code: 'zip_invalid_archive' })
})
