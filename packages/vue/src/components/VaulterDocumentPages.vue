<script setup lang="ts">
import { computed } from 'vue'
import {
  buildBlockPlan,
  FollowUpChain,
  type PagePlan,
  type PaginationBlockInput,
  type PaginationSectionGeometry,
} from '@vaulter/editor-pro-docx'

export interface VaulterDocumentPagesProps {
  blocks: readonly PaginationBlockInput[]
  section: PaginationSectionGeometry
  pageHeightPx: number
  fontKey?: string
  scale?: number
  /** When false, falls back to continuous (unpaginated) reading mode. */
  enabled?: boolean
}

const props = withDefaults(defineProps<VaulterDocumentPagesProps>(), {
  fontKey: 'default',
  scale: 1,
  enabled: true,
})

const paginationResult = computed<{
  plan: PagePlan
  warnings: string[]
  printVerified: boolean
}>(() => {
  if (!props.enabled) {
    const emptyPlan: PagePlan = {
      pages: [
        {
          pageIndex: 0,
          sectionId: props.section.sectionId,
          blockIds: props.blocks.map((b) => b.id),
          repeatedHeaderIds: [],
          footnoteHeightPx: 0,
          contentHeightPx: props.blocks.reduce((sum, b) => sum + Math.max(0, b.heightPx), 0),
          overflowPx: 0,
        },
      ],
      blockIndex: buildBlockPlan([], props.section, props.pageHeightPx, props.fontKey).blockIndex,
      fontKey: props.fontKey,
      signature: 'continuous',
      warnings: [],
      clippedBlockIds: [],
    }
    return { plan: emptyPlan, warnings: [], printVerified: false }
  }

  const chain = new FollowUpChain()
  const plan = buildBlockPlan(props.blocks, props.section, props.pageHeightPx, props.fontKey)
  const step = chain.record(plan)
  const warnings = [...step.plan.warnings]
  if (step.warning) warnings.push(step.warning)

  const printVerified =
    step.status !== 'cycle' &&
    step.status !== 'limit' &&
    step.plan.clippedBlockIds.length === 0

  return {
    plan: step.plan,
    warnings,
    printVerified,
  }
})
</script>

<template>
  <div
    class="vaulter-document-pages"
    :data-mode="props.enabled ? 'paged' : 'continuous'"
    :data-print-verified="paginationResult.printVerified ? 'true' : 'false'"
    :style="{ transform: props.scale !== 1 ? `scale(${props.scale})` : undefined, transformOrigin: 'top left' }"
  >
    <div v-if="paginationResult.warnings.length > 0" class="vaulter-document-pages__warnings" role="alert">
      <p v-for="(warning, idx) in paginationResult.warnings" :key="idx" class="vaulter-document-pages__warning">
        {{ warning }}
      </p>
    </div>

    <div
      v-for="page in paginationResult.plan.pages"
      :key="`${page.sectionId}-${page.pageIndex}`"
      class="vaulter-document-pages__page"
      :data-page-index="page.pageIndex"
      :data-section-id="page.sectionId"
    >
      <div v-if="page.repeatedHeaderIds.length > 0" class="vaulter-document-pages__repeated-header">
        <slot name="header" :header-ids="page.repeatedHeaderIds" :page="page" />
      </div>
      <div class="vaulter-document-pages__body">
        <slot name="page" :page="page" :block-ids="page.blockIds" />
      </div>
      <div v-if="page.footnoteHeightPx > 0" class="vaulter-document-pages__footnotes">
        <slot name="footnotes" :page="page" :footnote-height-px="page.footnoteHeightPx" />
      </div>
    </div>
  </div>
</template>
