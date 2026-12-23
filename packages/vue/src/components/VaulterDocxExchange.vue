<script setup lang="ts">
import { computed, onMounted, ref, shallowRef, watch } from 'vue'
import type { DocxProfileId, LossReport } from '@vaulter/editor-pro-docx/browser'
import { ReviewApiError, useReviewClient, type ReviewClient } from '../api/reviewClient'
import { useDocxExchange } from '../composables/useDocxExchange'
import type { ApplyExchangeReceipt, DocumentRelease, ExchangeFormat, ExchangeJob } from '../types/review'

function makeExchangeOpaqueKey(prefix: string): string {
  if (typeof globalThis.crypto?.randomUUID === 'function') {
    return `${prefix}-${globalThis.crypto.randomUUID()}`
  }
  return `${prefix}-${Date.now()}-${Math.random().toString(16).slice(2)}`
}

const props = withDefaults(
  defineProps<{
    nodeId: string
    client?: ReviewClient
    initialJobId?: string | null
    storageKey?: string
    pollIntervalMs?: number
    defaultProfile?: DocxProfileId
    currentGeneration?: number | null
    currentPosition?: number | null
    sourceRevisionId?: string | null
    approvalId?: string | null
    availableFormats?: readonly ExchangeFormat[]
    recipientSubject?: string | null
    expiresAt?: string | null
    mode?: 'exchange' | 'release'
    autoReconnect?: boolean
  }>(),
  {
    client: undefined,
    initialJobId: null,
    storageKey: undefined,
    pollIntervalMs: 1200,
    defaultProfile: 'discussions',
    currentGeneration: null,
    currentPosition: null,
    sourceRevisionId: null,
    approvalId: null,
    availableFormats: () => ['docx'] as ExchangeFormat[],
    recipientSubject: null,
    expiresAt: null,
    mode: 'exchange',
    autoReconnect: true,
  },
)

const emit = defineEmits<{
  registered: [job: ExchangeJob]
  reconnected: [job: ExchangeJob | null]
  applied: [receipt: ApplyExchangeReceipt]
  downloaded: [blob: Blob]
  released: [release: DocumentRelease]
  error: [error: unknown]
}>()

const selectedFile = ref<File | null>(null)
const selectedFormat = ref<ExchangeFormat>('docx')
const formatOffered = computed(() => props.availableFormats.includes(selectedFormat.value))
const publishedRelease = shallowRef<DocumentRelease | null>(null)
const releaseError = shallowRef<Error | null>(null)
const publishingRelease = ref(false)
const activeClient = props.client ?? useReviewClient()

const {
  job,
  jobId,
  profile,
  loading,
  polling,
  applying,
  applyConfirmed,
  previewStale,
  applyReceipt,
  error,
  diagnosticsReport,
  previewDocument,
  canApply,
  canDownload,
  uploadFile,
  registerExport,
  reconnect,
  refreshStatus,
  applyImport,
  downloadExport,
  stopPolling,
} = useDocxExchange({
  nodeId: () => props.nodeId,
  client: props.client,
  initialJobId: props.initialJobId,
  storageKey: props.storageKey,
  pollIntervalMs: props.pollIntervalMs,
  defaultProfile: props.defaultProfile,
})

function onFileChange(event: Event): void {
  const input = event.target as HTMLInputElement | null
  selectedFile.value = input?.files?.[0] ?? null
}

async function handleUpload(): Promise<ExchangeJob | null> {
  if (!selectedFile.value) {
    return null
  }
  try {
    const created = await uploadFile(selectedFile.value, {
      profileId: profile.value,
      sourceGeneration: props.currentGeneration,
      sourcePosition: props.currentPosition,
    })
    emit('registered', created)
    return created
  } catch (caught) {
    emit('error', caught)
    return null
  }
}

const activeError = computed(() => releaseError.value ?? error.value)
const sourceAclDenied = computed(
  () => activeError.value instanceof ReviewApiError && activeError.value.code === 'exchange_source_access_denied',
)

async function handleExport(): Promise<ExchangeJob | null> {
  try {
    const created = await registerExport({
      request_key: makeExchangeOpaqueKey('exp-docx'),
      format: selectedFormat.value,
      profile_id: profile.value,
      ...(props.sourceRevisionId ? { source_revision_id: props.sourceRevisionId } : {}),
      ...(props.currentGeneration !== null ? { source_generation: props.currentGeneration } : {}),
      ...(props.currentPosition !== null ? { source_position: props.currentPosition } : {}),
    })
    emit('registered', created)
    return created
  } catch (caught) {
    emit('error', caught)
    return null
  }
}

const releasePayload = computed(() => ({
  revision_id: props.sourceRevisionId,
  approval_id: props.approvalId,
  ...(props.recipientSubject !== null ? { recipient_subject: props.recipientSubject } : {}),
  ...(props.expiresAt ? { expires_at: props.expiresAt } : {}),
  format: selectedFormat.value,
  profile_id: profile.value,
}))
const releaseRequest = computed(() => JSON.stringify([props.nodeId, releasePayload.value]))
const pendingReleases = new Map<string, string>()
const retryRelease = ref(false)
watch(releaseRequest, request => {
  publishedRelease.value = null
  releaseError.value = null
  retryRelease.value = pendingReleases.has(request)
})

async function handlePublishRelease(): Promise<DocumentRelease | null> {
  const releasesApi = activeClient.exchange.releases
  if (!releasesApi || publishingRelease.value || !formatOffered.value) {
    return null
  }
  const request = releaseRequest.value
  const key = pendingReleases.get(request) ?? makeExchangeOpaqueKey('rel')
  pendingReleases.set(request, key)
  publishingRelease.value = true
  releaseError.value = null
  publishedRelease.value = null
  try {
    const release = await releasesApi.create(props.nodeId, releasePayload.value, key)
    pendingReleases.delete(request)
    if (releaseRequest.value !== request) return null
    retryRelease.value = false
    publishedRelease.value = release
    emit('released', release)
    return release
  } catch (caught) {
    if (releaseRequest.value !== request) return null
    retryRelease.value = true
    releaseError.value = caught instanceof Error ? caught : new Error(String(caught))
    emit('error', caught)
    return null
  } finally {
    publishingRelease.value = false
  }
}

async function handleReconnect(): Promise<ExchangeJob | null> {
  try {
    const recovered = await reconnect()
    emit('reconnected', recovered)
    return recovered
  } catch (caught) {
    emit('error', caught)
    return null
  }
}

async function handleApply(): Promise<ApplyExchangeReceipt | null> {
  try {
    const receipt = await applyImport()
    emit('applied', receipt)
    return receipt
  } catch (caught) {
    emit('error', caught)
    return null
  }
}

async function handleDownload(): Promise<Blob | null> {
  try {
    const blob = await downloadExport()
    emit('downloaded', blob)
    return blob
  } catch (caught) {
    emit('error', caught)
    return null
  }
}

onMounted(() => {
  if (props.autoReconnect && jobId.value) {
    void handleReconnect()
  }
})

defineExpose({
  job,
  jobId,
  profile,
  loading,
  polling,
  applying,
  applyConfirmed,
  applyReceipt,
  error: activeError,
  sourceAclDenied,
  publishedRelease,
  publishingRelease,
  selectedFormat,
  diagnosticsReport,
  previewDocument,
  canApply,
  canDownload,
  upload: handleUpload,
  exportDocx: handleExport,
  publishRelease: handlePublishRelease,
  reconnect: handleReconnect,
  refresh: refreshStatus,
  apply: handleApply,
  download: handleDownload,
  stopPolling,
})
</script>

<template>
  <section
    class="vaulter-docx-exchange"
    aria-label="Server DOCX exchange"
    :data-job-id="job?.id ?? jobId ?? ''"
    :data-job-state="job?.state ?? 'idle'"
    :data-polling="polling ? 'true' : 'false'"
  >
    <header class="vaulter-docx-exchange__controls">
      <label class="vaulter-docx-exchange__field">
        <span>DOCX File</span>
        <input
          type="file"
          accept=".docx,application/vnd.openxmlformats-officedocument.wordprocessingml.document"
          data-control="file"
          :disabled="loading || applying"
          @change="onFileChange"
        />
      </label>

      <label class="vaulter-docx-exchange__field">
        <span>Profile</span>
        <select v-model="profile" data-control="profile" :disabled="loading || applying || publishingRelease">
          <option value="standard">Standard</option>
          <option value="discussions">Discussions</option>
          <option value="legacy-discussions">Legacy Discussions</option>
          <option value="revisions">Revisions</option>
          <option value="strict-ooxml">Strict OOXML</option>
        </select>
      </label>

      <label v-if="mode === 'release'" class="vaulter-docx-exchange__field">
        <span>Format</span>
        <select v-model="selectedFormat" data-control="format" :disabled="publishingRelease">
          <option v-if="availableFormats.includes('docx')" value="docx">DOCX</option>
          <option v-if="availableFormats.includes('pdf')" value="pdf">PDF</option>
        </select>
      </label>

      <button
        v-if="mode === 'exchange'"
        type="button"
        data-action="upload-import"
        :disabled="!selectedFile || loading || applying"
        @click="handleUpload"
      >
        Upload DOCX Preview
      </button>

      <button
        v-if="mode === 'exchange'"
        type="button"
        data-action="start-export"
        :disabled="loading || applying"
        @click="handleExport"
      >
        Export DOCX
      </button>

      <button
        v-if="mode === 'release'"
        type="button"
        data-action="publish-release"
        :disabled="publishingRelease || !formatOffered"
        @click="handlePublishRelease"
      >
        {{ publishingRelease ? 'Publishing…' : retryRelease ? 'Retry same release request' : 'Publish Release' }}
      </button>

      <button
        v-if="mode === 'exchange' && jobId"
        type="button"
        data-action="reconnect-job"
        :disabled="loading"
        @click="handleReconnect"
      >
        Reconnect Status
      </button>
    </header>

    <p v-if="mode === 'release' && !formatOffered" role="status" data-format-unavailable>
      This format is unavailable. Select another available format to start a new release.
    </p>
    <p
      v-if="activeError"
      class="vaulter-docx-exchange__error"
      role="alert"
      data-error="true"
      :data-error-code="sourceAclDenied ? 'exchange_source_access_denied' : undefined"
    >
      {{ activeError.message }}
    </p>

    <div v-if="publishedRelease" class="vaulter-docx-exchange__release" :data-release-id="publishedRelease.id">
      Published release {{ publishedRelease.id }} ({{ publishedRelease.format.toUpperCase() }}, sha256 {{ publishedRelease.artifact_sha256.slice(0, 12) }}…)
    </div>

    <div v-if="job" class="vaulter-docx-exchange__status" :data-state="job.state">
      <strong>Job {{ job.id }}</strong>
      <span data-status="state"> — {{ job.state }}</span>
      <span v-if="job.error_code" data-status="error-code"> ({{ job.error_code }})</span>

      <div v-if="diagnosticsReport" class="vaulter-docx-exchange__report">
        <div class="vaulter-docx-exchange__summary">
          <span data-summary="info">Info: {{ (diagnosticsReport as LossReport).summary.info }}</span>
          <span data-summary="warning">Warnings: {{ (diagnosticsReport as LossReport).summary.warning }}</span>
          <span data-summary="error">Errors: {{ (diagnosticsReport as LossReport).summary.error }}</span>
        </div>

        <p
          v-if="(diagnosticsReport as LossReport).blocked"
          class="vaulter-docx-exchange__blocked"
          role="alert"
        >
          Blocked: {{ (diagnosticsReport as LossReport).blocking_reasons.join('; ') }}
        </p>

        <ul
          v-if="(diagnosticsReport as LossReport).diagnostics.length > 0"
          class="vaulter-docx-exchange__diagnostics"
        >
          <li
            v-for="(diag, index) in (diagnosticsReport as LossReport).diagnostics"
            :key="`${diag.code}-${index}`"
            :data-diagnostic-code="diag.code"
            :data-severity="diag.severity"
            :data-category="diag.category"
            :data-approval-impact="diag.approval_impact"
          >
            <strong>{{ diag.category ?? diag.feature }} · {{ diag.severity }}</strong>
            <code>{{ diag.location }}</code> — {{ diag.message }}
            <span v-if="diag.approval_impact === 'blocked'">Import and approval blocked.</span>
            <span v-else-if="diag.approval_impact === 'review'">Review before approval.</span>
            <small>{{ diag.example ?? diag.feature }} · {{ diag.code }}</small>
            <small v-if="'stageId' in diag && diag.stageId" data-stage-id> · stage: {{ diag.stageId }}</small>
            <small v-if="'sourceCoord' in diag && diag.sourceCoord" data-source-coord> · source: {{ diag.sourceCoord }}</small>
          </li>
        </ul>
      </div>

      <div v-if="previewDocument" class="vaulter-docx-exchange__preview" data-preview-ready="true">
        Preview ready ({{ Array.isArray(previewDocument.content) ? previewDocument.content.length : 0 }} top-level blocks).
      </div>

      <div
        v-if="job.kind === 'import' && job.state === 'preview_ready'"
        class="vaulter-docx-exchange__apply"
      >
        <p v-if="previewStale" role="alert" data-preview-stale>
          The document changed. Upload the original DOCX again to compare it with the latest version.
        </p>
        <label class="vaulter-docx-exchange__confirm">
          <input
            v-model="applyConfirmed"
            type="checkbox"
            data-control="confirm-apply"
            :disabled="applying || previewStale || Boolean(diagnosticsReport?.blocked)"
          />
          <span>Confirm replacing the current document head with this DOCX preview.</span>
        </label>

        <button
          type="button"
          data-action="apply-import"
          :disabled="!canApply"
          @click="handleApply"
        >
          {{ applying ? 'Applying…' : 'Confirm & Apply Import' }}
        </button>
      </div>

      <div v-if="applyReceipt" class="vaulter-docx-exchange__receipt" data-applied="true">
        Applied receipt: {{ applyReceipt.apply_receipt_id ?? 'pending' }}
        (command {{ applyReceipt.apply_command_id }}).
      </div>

      <div v-if="canDownload" class="vaulter-docx-exchange__download">
        <button
          type="button"
          data-action="download-export"
          @click="handleDownload"
        >
          Download Exported DOCX
        </button>
      </div>
    </div>
  </section>
</template>
