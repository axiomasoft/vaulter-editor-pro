<script setup lang="ts">
import { onMounted, ref } from 'vue'
import type { ReviewClient } from '../api/reviewClient'
import { useDocumentReleases } from '../composables/useDocumentReleases'
import type { DocumentRelease } from '../types/review'

const props = withDefaults(
  defineProps<{
    nodeId: string
    client?: ReviewClient
    initialReleases?: DocumentRelease[]
    autoLoad?: boolean
  }>(),
  {
    client: undefined,
    initialReleases: () => [],
    autoLoad: true,
  },
)

const emit = defineEmits<{
  downloaded: [releaseId: string, blob: Blob]
  revoked: [release: DocumentRelease]
  error: [error: unknown]
}>()

const {
  releases,
  loading,
  revoking,
  error,
  sourceAccessDenied,
  refresh,
  download,
  revoke,
} = useDocumentReleases({
  nodeId: () => props.nodeId,
  client: props.client,
  initialReleases: props.initialReleases,
})

const nowIso = ref(new Date().toISOString())

function releaseStatus(rel: DocumentRelease): 'active' | 'revoked' | 'expired' {
  if (rel.revoked_at) return 'revoked'
  if (rel.expires_at && rel.expires_at <= nowIso.value) return 'expired'
  return 'active'
}

async function handleRefresh(): Promise<void> {
  nowIso.value = new Date().toISOString()
  try {
    await refresh()
  } catch (caught) {
    emit('error', caught)
  }
}

async function handleDownload(releaseId: string): Promise<void> {
  try {
    const blob = await download(releaseId)
    emit('downloaded', releaseId, blob)
  } catch (caught) {
    emit('error', caught)
  }
}

async function handleRevoke(releaseId: string): Promise<void> {
  try {
    const updated = await revoke(releaseId)
    emit('revoked', updated)
  } catch (caught) {
    emit('error', caught)
  }
}

onMounted(() => {
  if (props.autoLoad && props.initialReleases.length === 0) {
    void handleRefresh()
  }
})

defineExpose({
  releases,
  loading,
  revoking,
  error,
  sourceAccessDenied,
  refresh: handleRefresh,
  download: handleDownload,
  revoke: handleRevoke,
})
</script>

<template>
  <section class="vaulter-release-list" aria-label="Document releases" :data-node-id="nodeId">
    <header class="vaulter-release-list__header">
      <h3>Published Releases</h3>
      <button type="button" data-action="refresh-releases" :disabled="loading" @click="handleRefresh">
        {{ loading ? 'Loading…' : 'Refresh' }}
      </button>
    </header>

    <p
      v-if="error"
      class="vaulter-release-list__error"
      role="alert"
      data-error="true"
      :data-error-code="sourceAccessDenied ? 'exchange_source_access_denied' : undefined"
    >
      <template v-if="sourceAccessDenied">
        Access to an embedded source required by this release was denied or trashed.
      </template>
      <template v-else>
        {{ error.message }}
      </template>
    </p>

    <ul v-if="releases.length > 0" class="vaulter-release-list__items">
      <li
        v-for="rel in releases"
        :key="rel.id"
        class="vaulter-release-list__item"
        :data-release-id="rel.id"
        :data-release-status="releaseStatus(rel)"
      >
        <div class="vaulter-release-list__meta">
          <strong>{{ rel.title || `Release ${rel.id.slice(0, 8)}` }}</strong>
          <span class="vaulter-release-list__format">{{ rel.format.toUpperCase() }}</span>
          <span class="vaulter-release-list__status" data-role="status">{{ releaseStatus(rel) }}</span>
          <span class="vaulter-release-list__sha">sha256: {{ rel.artifact_sha256.slice(0, 12) }}…</span>
        </div>

        <ul v-if="rel.sources.length > 0" class="vaulter-release-list__sources">
          <li
            v-for="src in rel.sources"
            :key="src.id"
            class="vaulter-release-list__source"
            :data-source-node="src.source_node_id"
          >
            {{ src.source_kind }}: {{ src.display_text }} ({{ src.value_sha256.slice(0, 8) }})
          </li>
        </ul>

        <div class="vaulter-release-list__actions">
          <button
            type="button"
            data-action="download-release"
            :disabled="releaseStatus(rel) !== 'active'"
            @click="handleDownload(rel.id)"
          >
            Download
          </button>
          <button
            v-if="releaseStatus(rel) === 'active'"
            type="button"
            data-action="revoke-release"
            :disabled="revoking"
            @click="handleRevoke(rel.id)"
          >
            Revoke
          </button>
        </div>
      </li>
    </ul>
    <p v-else class="vaulter-release-list__empty">No document releases recorded.</p>
  </section>
</template>
