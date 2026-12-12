<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref, shallowRef } from 'vue'
import { VaulterHistoryCompare } from '@vaulter/editor-pro-vue'

interface Assignment {
  id: string
  revision: string
}

interface Card extends Assignment {
  assigned: Record<string, unknown>
  draft: Record<string, unknown>
  proof: string
}

const params = new URLSearchParams(location.search)
const headers = { 'X-E2E-User': params.get('user') ?? '', Accept: 'application/json' }
const inbox = '/e2e/inbox'
const items = shallowRef<Assignment[]>([])
const card = shallowRef<Card>()
const inline = ref(false)
const compared = ref(false)
const reviewed = ref(false)
const pending = ref(false)
const status = ref('')
let sequence = 0

function clear() {
  items.value = []
  card.value = undefined
  reviewed.value = compared.value = inline.value = false
}

async function refresh(id: string | null, message = '') {
  const request = ++sequence
  clear()
  status.value = message
  try {
    const list = await fetch(inbox, { headers, cache: 'no-store' })
    if (!list.ok) throw new Error()
    const rows: Assignment[] = await list.json()
    if (sequence !== request) return
    items.value = rows
    if (!id) return
    const row = rows.find(item => item.id === id)
    if (!row) {
      status.value = 'Assignment unavailable'
      return
    }
    const result = await fetch(inbox + '/' + encodeURIComponent(id), { headers, cache: 'no-store' })
    if (!result.ok) throw new Error()
    const selected: Card = await result.json()
    if (sequence !== request) return
    if (selected.id !== row.id || selected.revision !== row.revision) throw new Error()
    card.value = selected
  } catch {
    if (sequence !== request) return
    clear()
    status.value = message || 'Assignment unavailable'
  }
}

async function approve() {
  const selected = card.value
  if (pending.value || !selected || inline.value || !compared.value || !reviewed.value) return
  pending.value = true
  ++sequence
  clear()
  let message = 'Decision unconfirmed. Check the workflow history.'
  try {
    const result = await fetch(inbox + '/' + encodeURIComponent(selected.id) + '/vote', {
      method: 'POST',
      headers: { ...headers, 'Content-Type': 'application/json' },
      body: JSON.stringify({ revision: selected.revision, proof: selected.proof }),
    })
    if (result.ok && (await result.json()).revision === selected.revision) {
      message = 'Approved revision ' + selected.revision
    } else if (result.status === 404) {
      message = 'Assignment unavailable'
    } else if (result.status === 409) {
      message = 'Comparison changed. Reopen the assignment.'
    }
  } catch {
    // The host may have recorded the vote. Do not retry it automatically.
  } finally {
    pending.value = false
    const url = new URL(location.href)
    url.searchParams.delete('assignment')
    history.replaceState(null, '', url)
    await refresh(null, message)
  }
}

function sync() {
  if (!pending.value) void refresh(new URLSearchParams(location.search).get('assignment'))
}

function restore(event: PageTransitionEvent) {
  if (event.persisted) sync()
}

onMounted(() => {
  sync()
  window.addEventListener('focus', sync)
  window.addEventListener('pageshow', restore)
})
onBeforeUnmount(() => {
  ++sequence
  window.removeEventListener('focus', sync)
  window.removeEventListener('pageshow', restore)
})
</script>

<template>
  <section aria-label="Review inbox" :aria-busy="pending">
    <h1>Review inbox</h1>
    <p role="status">{{ status }}</p>
    <ul>
      <li v-for="item in items" :key="item.id">
        <a :href="'?mode=inbox&user=' + encodeURIComponent(headers['X-E2E-User']) + '&assignment=' + encodeURIComponent(item.id)">
          Review revision {{ item.revision }}
        </a>
      </li>
    </ul>
    <article v-if="card">
      <h2>Assigned revision {{ card.revision }}</h2>
      <p v-if="inline">Working draft with changes from revision {{ card.revision }}. Return to Side-by-side to approve.</p>
      <p v-else>First pane shows revision {{ card.revision }}. Working draft with changes is for comparison only.</p>
      <p>Strikethrough marks deletions. Underlining marks additions.</p>
      <VaulterHistoryCompare
        :from-content="card.assigned"
        :to-content="card.draft"
        initial-layout="side-by-side"
        @layout-change="layout => { inline = layout === 'inline'; reviewed = false }"
        @compared="compared = true"
      />
      <label><input v-model="reviewed" type="checkbox" :disabled="inline || !compared"> I reviewed revision {{ card.revision }}</label>
      <button type="button" :disabled="inline || !reviewed || !compared" @click="approve">
        Approve revision {{ card.revision }}
      </button>
    </article>
  </section>
</template>

<style scoped>
:deep(.vaulter-history-compare[data-layout="side-by-side"] .vaulter-history-compare__panes) {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 22rem), 1fr));
  gap: 1rem;
}
:deep(.vaulter-diff-delete) { color: #8a1c24; text-decoration: line-through; }
:deep(.vaulter-diff-insert) { color: #155e28; text-decoration: underline; }
:deep(.vaulter-diff-mark-change) { outline: 1px dotted; }
</style>
