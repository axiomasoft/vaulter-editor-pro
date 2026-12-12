<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import { Editor, EditorContent } from '@tiptap/vue-3'
import StarterKit from '@tiptap/starter-kit'
import { BlockId, createVaulterClient } from '@vaulter/vue'
import { useCollaboration, uuidV4 } from '@vaulter/vue-collaboration'
import {
  createReviewClient, DEFAULT_REVIEW_CAPABILITIES, projectTrackedChanges,
  VaulterTrackedChanges, VaulterTrackedChangesPanel,
  type DocumentSuggestion, type SuggestionCapabilities, type TipTapDocumentJson,
  type TrackedProjection, type TrackedStructuralSuggestion, type TrackedTextSuggestion,
} from '@vaulter/editor-pro-vue'

declare const __PILOT_REVIEW_BUILD_ID__: string | null

const buildId = typeof __PILOT_REVIEW_BUILD_ID__ === 'undefined' ? 'review-local-e2e' : __PILOT_REVIEW_BUILD_ID__
const params = new URLSearchParams(location.search)
const nodeId = params.get('node') ?? ''
const headers: Record<string, string> = { Accept: 'application/json' }
if (buildId) headers['X-Vaulter-Review-Build'] = buildId
if (import.meta.env.DEV) headers['X-E2E-User'] = params.get('user') ?? '3'

const baseUrl = import.meta.env.DEV ? '/pilot-api/vaulter/v1' : '/api/vaulter/v1'
const client = createVaulterClient({ baseUrl, headers })
const review = createReviewClient({ baseUrl, headers })
const room = useCollaboration(nodeId, { client, supportedSchemaVersion: 2 })
const panel = ref<InstanceType<typeof VaulterTrackedChangesPanel> | null>(null)
const draft = shallowRef<Editor | null>(null)
const preview = shallowRef<Editor | null>(null)
const capabilities = shallowRef<SuggestionCapabilities | null>(null)
const projection = ref<TrackedProjection>('review')
const generation = ref(1)
const connected = room.connected
const status = ref('connecting')
const unsupported = ref('')
const sentUpdates = ref(0)
const saveStatus = ref('')
const saving = ref(false)
const draftBase = shallowRef<{ generation: number; position: number; schema: number } | null>(null)
let content: TipTapDocumentJson | null = null
let replaying = false
let refreshTimer: ReturnType<typeof setTimeout> | undefined
let refreshing = false

const canOutdent = computed(() => capabilities.value?.supported_kinds.includes('list_change') === true
  && capabilities.value.list_operations.includes('outdent_item') && draftBase.value !== null
  && typeof draft.value?.commands.liftListItem === 'function' && !saving.value)

function outdent(): boolean {
  return canOutdent.value && (draft.value?.commands.liftListItem('listItem') ?? false)
}

function workspaceLink(proposalId: string) {
  return '/office/workspace?' + new URLSearchParams({ proposal_id: proposalId })
}

async function save(suggestions: readonly (TrackedStructuralSuggestion | TrackedTextSuggestion)[]) {
  if (!draftBase.value || saving.value || replaying || !suggestions.length) return
  const base = draftBase.value
  saving.value = true
  saveStatus.value = 'saving'
  await nextTick()
  draft.value?.setEditable(false)
  try {
    for (const item of suggestions) {
      await review.suggestions!.save(nodeId, {
        id: item.suggestionId, group_id: item.groupId, parent_id: item.parentId,
        generation: base.generation, base_position: base.position, schema_version: base.schema,
        kind: item.kind, target_block_id: item.blockId, from: item.from, to: item.to,
        ...('payload' in item ? { payload: item.payload } : { before: item.before, after: item.after }),
      }, uuidV4())
    }
    await panel.value?.list()
    saveStatus.value = 'saved'
  } catch (error) {
    saveStatus.value = String(error)
  } finally {
    saving.value = false
    await nextTick()
    if (content) {
      resetDraft()
      renderProjection(projection.value)
    }
  }
}

function selectBlock(editor: Editor, blockId: string) {
  let target: number | null = null
  editor.state.doc.descendants((node, pos) => {
    if (node.attrs.blockId === blockId && node.isTextblock) target = pos + 1
  })
  if (target === null) return false
  return editor.commands.setTextSelection(target)
}

function replayOutdent(editor: Editor, item: DocumentSuggestion) {
  if (!selectBlock(editor, item.target_block_id)) return
  editor.commands.liftListItem('listItem')
}

function makeDraft() {
  return new Editor({
    content: content ?? undefined,
    extensions: [...schema(), VaulterTrackedChanges.configure({
      enabled: () => replaying || (!saving.value && !!draftBase.value),
      author: () => 'pilot-reviewer',
      capabilities: () => capabilities.value ?? DEFAULT_REVIEW_CAPABILITIES,
      createId: uuidV4,
      onSuggestions: suggestions => void save(suggestions),
      onStructuralSuggestions: suggestions => void save(suggestions),
      onUnsupportedEdit: (_transaction, reason) => { unsupported.value = reason ?? 'unsupported_edit' },
    })],
    editable: draftBase.value !== null,
  })
}

function schema() {
  return [StarterKit.configure({ trailingNode: false }), BlockId]
}

function resetDraft() {
  draft.value?.destroy()
  draft.value = makeDraft()
}

function renderProjection(mode: TrackedProjection) {
  projection.value = mode
  if (mode === 'review' || !content) return
  const editor = makeDraft()
  replaying = true
  try {
    for (const item of panel.value?.suggestions ?? []) {
      if (item.state === 'open' && !item.conflicted && !item.pending_commit
          && item.generation === generation.value && item.kind === 'list_change'
          && item.payload.listOp === 'outdent_item') {
        replayOutdent(editor, item)
      }
    }
    preview.value?.commands.setContent(projectTrackedChanges(editor.state.doc, mode).toJSON())
  } finally {
    replaying = false
    editor.destroy()
  }
}

async function refresh() {
  if (!nodeId || refreshing) return
  clearTimeout(refreshTimer)
  refreshing = true
  try {
    const response = await fetch(`${baseUrl}/documents/${encodeURIComponent(nodeId)}/content`, { headers })
    if (response.status === 409 && (await response.json()).code === 'document_state_pending') {
      status.value = 'awaiting-checkpoint'
      return
    }
    if (!response.ok) throw new Error(`Document content HTTP ${response.status}`)
    const { data } = await response.json()
    const allowed = await panel.value!.loadCapabilities()
    const position = allowed.draft_base
    capabilities.value = allowed
    generation.value = data.collab_epoch
    await nextTick()
    content = data.content
    draftBase.value = allowed.write_mode === 'journal'
      ? position?.generation === data.collab_epoch && position.state_version === data.state_version && position.position > 0
        ? { generation: position.generation, position: position.position, schema: data.schema_version }
        : null
      : { generation: data.collab_epoch, position: data.state_version, schema: data.schema_version }
    resetDraft()
    preview.value ??= new Editor({ content, extensions: schema(), editable: false })
    await panel.value?.list()
    renderProjection(projection.value)
    status.value = draftBase.value ? 'ready' : 'awaiting-checkpoint'
  } catch (error) {
    status.value = String(error)
  } finally {
    refreshing = false
    if (connected.value && status.value === 'awaiting-checkpoint') {
      refreshTimer = setTimeout(() => void refresh(), 250)
    }
  }
}

async function openRoom() {
  try {
    await room.connect()
  } catch (error) {
    status.value = String(error)
    // A cached shell can still attempt its Review reads if the room handshake is refused.
    await review.suggestions!.capabilities(nodeId).catch(() => undefined)
  }
}

watch(connected, value => {
  if (value) {
    void refresh()
  } else {
    clearTimeout(refreshTimer)
    capabilities.value = null
    draftBase.value = null
    draft.value?.setEditable(false)
  }
})
watch(room.doc, (doc, _previous, onCleanup) => {
  const observe = (transaction: { local: boolean; changed: Map<unknown, unknown> }) => {
    if (transaction.local && transaction.changed.size > 0) sentUpdates.value++
  }
  doc.on('afterTransaction', observe)
  onCleanup(() => doc.off('afterTransaction', observe))
}, { immediate: true })

onMounted(() => { if (nodeId) void openRoom() })
onBeforeUnmount(() => {
  clearTimeout(refreshTimer)
  draft.value?.destroy()
  preview.value?.destroy()
  room.dispose()
})
</script>

<template>
  <section data-testid="pilot-review" :data-build="buildId">
    <h1>Office Review</h1>
    <p v-if="!nodeId">Open a document from Workspace to start reviewing.</p>
    <template v-else>
      <p data-testid="pilot-review-status">{{ status }}</p>
      <button data-testid="review-refresh" type="button" @click="refresh">Refresh Review</button>
      <button data-testid="room-renew" type="button" @click="openRoom">Reconnect room</button>
      <button data-testid="outdent-item" type="button" :disabled="!canOutdent || projection !== 'review'" @mousedown.prevent @click="outdent">Outdent item</button>
      <span data-testid="review-save-status">{{ saveStatus }}</span>
      <span data-testid="unsupported-edit">{{ unsupported }}</span>
      <output data-testid="yjs-updates" hidden>{{ sentUpdates }}</output>
      <EditorContent v-if="projection === 'review'" :editor="draft" data-testid="pilot-review-editor" />
      <EditorContent v-else :editor="preview" data-testid="pilot-review-preview" />
      <VaulterTrackedChangesPanel
        :key="JSON.stringify([params.get('user'), nodeId, generation])"
        ref="panel"
        :capabilities="capabilities ?? undefined"
        :node-id="nodeId"
        :generation="generation"
        :client-options="{ client: review }"
        :auto-load="false"
        :proposal-url="params.get('assistant') === 'off' ? undefined : workspaceLink"
        @projection-change="renderProjection"
        @accepted="refresh"
        @rejected="refresh"
      />
    </template>
  </section>
</template>
