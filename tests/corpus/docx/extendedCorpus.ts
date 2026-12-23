import { DOCX_PROFILE_IDS } from '../../../packages/docx/src/model/profiles'
import type {
  DocxProfileId,
  DocxProjectionMode,
} from '../../../packages/docx/src/model/types'
import { ALL_DOCX_CORPUS_FIXTURES, type CorpusFixtureSpec } from './corpus'

export type CorpusOrigin = 'synthetic' | 'reference-office' | 'licensed-client'

export interface CorpusManifestEntry {
  id: string
  file?: string
  inputDigest: string
  origin: CorpusOrigin
  permission: string
  profile: DocxProfileId
  applicableProfiles: DocxProfileId[]
  projection: DocxProjectionMode
  expectedFeatures: string[]
  expectedLosses: string[]
  referenceApp: string
  fonts: string[]
  viewport: { width: number; height: number }
  tolerance: { layoutPx: number; semanticExact: boolean }
  owner: string
  wordVerified?: boolean
}

const text = (
  value: string,
  marks?: Array<{ type: string; attrs?: Record<string, unknown> }>,
) => ({
  type: 'text',
  text: value,
  ...(marks ? { marks } : {}),
})

const paragraph = (
  value: string,
  attrs?: Record<string, unknown>,
  marks?: Array<{ type: string; attrs?: Record<string, unknown> }>,
) => ({
  type: 'paragraph',
  ...(attrs ? { attrs } : {}),
  content: [text(value, marks)],
})

/**
 * D7: Table with 2x2 merge and nested table/grid inside a cell.
 * Every cell's content is checked independently during roundtrip verification.
 */
export const CORPUS_D7: CorpusFixtureSpec = {
  id: 'D7',
  title: 'Merged Table and Nested Grid',
  sourceMarker: {
    nodeId: 'corpus-d7',
    generation: 1,
    position: 70,
    schemaVersion: 2,
    contentHash: 'corpus-d7-v1',
  },
  document: {
    type: 'doc',
    content: [
      {
        type: 'table',
        attrs: {
          blockId: 'd7_outer_tbl',
          width: 480,
          gridColsDxa: [2400, 2400, 2400],
        },
        content: [
          {
            type: 'tableRow',
            attrs: { isHeader: true },
            content: [
              {
                type: 'tableHeader',
                attrs: { colspan: 2, rowspan: 1, colwidth: [160, 160] },
                content: [paragraph('D7 Merged Header Span', { blockId: 'd7_h_merged' })],
              },
              {
                type: 'tableHeader',
                attrs: { colspan: 1, rowspan: 1, colwidth: [160] },
                content: [paragraph('D7 Side Header', { blockId: 'd7_h_side' })],
              },
            ],
          },
          {
            type: 'tableRow',
            content: [
              {
                type: 'tableCell',
                attrs: { colspan: 1, rowspan: 1, colwidth: [160] },
                content: [paragraph('D7 Left Cell', { blockId: 'd7_c_left' })],
              },
              {
                type: 'tableCell',
                attrs: { colspan: 2, rowspan: 1, colwidth: [160, 160] },
                content: [
                  paragraph('D7 Outer Host Cell', { blockId: 'd7_c_host' }),
                  {
                    type: 'table',
                    attrs: {
                      blockId: 'd7_inner_tbl',
                      gridColsDxa: [1400, 1400],
                    },
                    content: [
                      {
                        type: 'tableRow',
                        content: [
                          {
                            type: 'tableCell',
                            attrs: { colspan: 1, rowspan: 1, colwidth: [100] },
                            content: [paragraph('D7 Inner A1', { blockId: 'd7_in_a1' })],
                          },
                          {
                            type: 'tableCell',
                            attrs: { colspan: 1, rowspan: 1, colwidth: [100] },
                            content: [paragraph('D7 Inner B1', { blockId: 'd7_in_b1' })],
                          },
                        ],
                      },
                    ],
                  },
                ],
              },
            ],
          },
        ],
      },
    ],
  },
}

/**
 * D8: Two sections with distinct first-page header/footer and inherited default footer.
 */
export const CORPUS_D8: CorpusFixtureSpec = {
  id: 'D8',
  title: 'Two Sections with Distinct First-Page and Inherited Headers/Footers',
  sourceMarker: {
    nodeId: 'corpus-d8',
    generation: 1,
    position: 80,
    schemaVersion: 2,
    contentHash: 'corpus-d8-v1',
  },
  document: {
    type: 'doc',
    content: [
      paragraph('D8 Section 1 body text', { blockId: 'd8_s1_p1' }),
      { type: 'sectionBreak', attrs: { id: 'd8_sec_1' } },
      paragraph('D8 Section 2 first page body', { blockId: 'd8_s2_p1' }),
      { type: 'pageBreak' },
      paragraph('D8 Section 2 following page body', { blockId: 'd8_s2_p2' }),
    ],
  },
  sections: [
    {
      id: 'd8_sec_1',
      type: 'nextPage',
      titlePg: false,
      headers: {
        default: 'D8 Section 1 Default Header',
      },
      footers: {
        default: 'D8 Inherited Default Footer',
      },
    },
    {
      id: 'd8_sec_2',
      type: 'nextPage',
      titlePg: true,
      headers: {
        default: 'D8 Section 2 Default Header',
        first: 'D8 Section 2 First Header',
      },
      footers: {
        first: 'D8 Section 2 First Footer',
        // default footer omitted intentionally to verify inheritance from d8_sec_1
      },
    },
  ],
}

/**
 * D9: Field placeholder, bookmark wrapper, and internal anchor link.
 */
export const CORPUS_D9: CorpusFixtureSpec = {
  id: 'D9',
  title: 'Bookmark Wrapper and Internal Field Reference',
  sourceMarker: {
    nodeId: 'corpus-d9',
    generation: 1,
    position: 90,
    schemaVersion: 2,
    contentHash: 'corpus-d9-v1',
  },
  document: {
    type: 'doc',
    content: [
      {
        type: 'heading',
        attrs: { level: 2, blockId: 'd9_h1' },
        content: [
          { type: 'bookmark', attrs: { id: 'd9_bm_1', name: 'd9_clause' } },
          text('D9 Referenced Clause'),
        ],
      },
      {
        type: 'paragraph',
        attrs: { blockId: 'd9_p1' },
        content: [
          text('See '),
          text('Clause Ref', [{ type: 'link', attrs: { href: '#d9_clause' } }]),
          text(' (field: PAGE)'),
        ],
      },
    ],
  },
}

/**
 * D10: Tracked replacement group and footnote.
 */
export const CORPUS_D10: CorpusFixtureSpec = {
  id: 'D10',
  title: 'Tracked Replacement and Footnote',
  sourceMarker: {
    nodeId: 'corpus-d10',
    generation: 1,
    position: 100,
    schemaVersion: 2,
    contentHash: 'corpus-d10-v1',
  },
  document: {
    type: 'doc',
    content: [
      {
        type: 'paragraph',
        attrs: { blockId: 'd10_p1' },
        content: [
          text('Notice period '),
          text('10', [
            {
              type: 'suggestion',
              attrs: {
                id: 'd10-del-10',
                type: 'replaceDeletion',
                groupId: 'd10-grp-notice',
                userId: 'reviewer-1',
                createdAt: '2026-12-23T08:00:00Z',
                userMetadata: { name: 'Synthetic Reviewer' },
              },
            },
          ]),
          text('30', [
            {
              type: 'suggestion',
              attrs: {
                id: 'd10-ins-30',
                type: 'replaceInsertion',
                groupId: 'd10-grp-notice',
                userId: 'reviewer-1',
                createdAt: '2026-12-23T08:00:00Z',
                userMetadata: { name: 'Synthetic Reviewer' },
              },
            },
          ]),
          text(' business days'),
          {
            type: 'footnote',
            attrs: { id: 1 },
            content: [paragraph('D10 explanatory footnote.', { blockId: 'd10_fn_1' })],
          },
          text('.'),
        ],
      },
    ],
  },
}

/**
 * D11: Cyrillic, emoji, RTL text, and explicit hard break.
 */
export const CORPUS_D11: CorpusFixtureSpec = {
  id: 'D11',
  title: 'Cyrillic Emoji RTL and Line Break',
  sourceMarker: {
    nodeId: 'corpus-d11',
    generation: 1,
    position: 110,
    schemaVersion: 2,
    contentHash: 'corpus-d11-v1',
  },
  document: {
    type: 'doc',
    content: [
      {
        type: 'paragraph',
        attrs: { blockId: 'd11_p1' },
        content: [
          text('Привет, мир! 📄'),
          { type: 'hardBreak' },
          text('مرحبا بالعالم'),
        ],
      },
    ],
  },
}

/**
 * D12: Forbidden link scheme and quota/limit boundary fixture (negative probe).
 */
export const CORPUS_D12: CorpusFixtureSpec = {
  id: 'D12',
  title: 'Forbidden Link Scheme and Boundary Probe',
  sourceMarker: {
    nodeId: 'corpus-d12',
    generation: 1,
    position: 120,
    schemaVersion: 2,
    contentHash: 'corpus-d12-v1',
  },
  document: {
    type: 'doc',
    content: [
      {
        type: 'paragraph',
        attrs: { blockId: 'd12_p1' },
        content: [
          text('Unsafe link '),
          text('blocked target', [
            { type: 'link', attrs: { href: 'javascript:alert(1)' } },
          ]),
        ],
      },
    ],
  },
}

export const ALL_EXTENDED_DOCX_CORPUS_FIXTURES: readonly CorpusFixtureSpec[] = [
  CORPUS_D7,
  CORPUS_D8,
  CORPUS_D9,
  CORPUS_D10,
  CORPUS_D11,
  CORPUS_D12,
]

export const ALL_DO02_FIXTURES: readonly CorpusFixtureSpec[] = [
  ...ALL_DOCX_CORPUS_FIXTURES,
  ...ALL_EXTENDED_DOCX_CORPUS_FIXTURES,
]

const KNOWN_FIXTURE_IDS = new Set<string>([
  ...ALL_DO02_FIXTURES.map((f) => f.id),
  'D6',
])

const KNOWN_PROFILES = new Set<string>(DOCX_PROFILE_IDS)

/**
 * Validates manifest entries against known fixture IDs and known profiles.
 * Throws immediately on any unknown sample or profile so manifest assembly fails closed.
 */
export function validateManifestEntries(entries: readonly CorpusManifestEntry[]): void {
  const seen = new Set<string>()
  for (const entry of entries) {
    if (!KNOWN_FIXTURE_IDS.has(entry.id)) {
      throw new Error(`Unknown corpus fixture id in manifest: "${entry.id}"`)
    }
    if (seen.has(entry.id)) {
      throw new Error(`Duplicate corpus fixture id in manifest: "${entry.id}"`)
    }
    seen.add(entry.id)

    if (!KNOWN_PROFILES.has(entry.profile)) {
      throw new Error(`Unknown profile "${entry.profile}" for fixture "${entry.id}"`)
    }
    for (const p of entry.applicableProfiles) {
      if (!KNOWN_PROFILES.has(p)) {
        throw new Error(`Unknown applicableProfile "${p}" for fixture "${entry.id}"`)
      }
    }
  }
}
