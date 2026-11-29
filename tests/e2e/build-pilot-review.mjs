import { execFile } from 'node:child_process'
import { readFileSync } from 'node:fs'
import { createRequire } from 'node:module'
import { resolve } from 'node:path'
import { fileURLToPath } from 'node:url'
import { promisify } from 'node:util'
import { build } from 'vite'
import vue from '@vitejs/plugin-vue'

const root = fileURLToPath(new URL('../../', import.meta.url))
const require = createRequire(import.meta.url)
const legacy = process.env.VAULTER_LEGACY_REVIEW_ROOT
const editorRoot = legacy ? resolve(legacy) : root
const { stdout } = await promisify(execFile)('git', ['rev-parse', 'HEAD'], { cwd: editorRoot, encoding: 'utf8' })
const source = stdout.trim()
const buildId = legacy ? null : process.env.VAULTER_REVIEW_BUILD_ID
if (legacy ? !source.startsWith('5c0ba4b') : !new RegExp(`^review-${source}-[a-zA-Z0-9][a-zA-Z0-9._-]{0,79}$`).test(buildId ?? '')) {
  throw new Error('Set VAULTER_REVIEW_BUILD_ID=review-<full source SHA>-<job ID>, or point VAULTER_LEGACY_REVIEW_ROOT at the 5c0ba4b checkout')
}
const editorVue = resolve(editorRoot, 'packages/vue')
const output = resolve(process.argv[2] ?? resolve(root, 'build/pilot-review'))
const readVersion = path => JSON.parse(readFileSync(path, 'utf8')).version
const metadata = {
  build_id: buildId,
  source,
  review_version: readVersion(resolve(editorVue, 'package.json')),
  tiptap_version: readVersion(resolve(require.resolve('@tiptap/core', { paths: [editorVue] }), '../../package.json')),
}

await build({
  configFile: false,
  root: editorRoot,
  define: { __PILOT_REVIEW_BUILD_ID__: JSON.stringify(buildId) },
  plugins: [vue(), {
    name: 'pilot-review-release',
    enforce: 'post',
    generateBundle(_options, bundle) {
      const entry = bundle['pilot-review.js']
      for (const [name, asset] of Object.entries(bundle)) {
        if (asset.type === 'asset' && name.endsWith('.css')) {
          entry.code += `\ndocument.head.append(Object.assign(document.createElement('style'),{textContent:${JSON.stringify(String(asset.source))}}));\n`
          delete bundle[name]
        }
      }
      this.emitFile({ type: 'asset', fileName: 'pilot-review-build.json', source: JSON.stringify(metadata) + '\n' })
    },
  }],
  resolve: {
    alias: {
      '@vaulter/editor-pro-vue': resolve(editorVue, 'src/index.ts'),
      '@vaulter/vue': resolve(root, '../vaulter/packages/vue/src/index.ts'),
      '@vaulter/vue-collaboration': resolve(root, '../vaulter-collaboration/packages/vue-collaboration/src/index.ts'),
      '@vaulter/editor-pro-docx/browser': resolve(editorRoot, 'packages/docx/src/browser.ts'),
    },
    dedupe: ['vue', 'yjs', 'lib0', '@tiptap/core', '@tiptap/pm', '@tiptap/y-tiptap', '@tiptap/vue-3', '@tiptap/starter-kit'],
  },
  build: {
    target: 'esnext',
    outDir: output,
    rollupOptions: {
      input: resolve(root, 'tests/e2e/frontend/pilot-review.ts'),
      output: { entryFileNames: 'pilot-review.js', inlineDynamicImports: true },
    },
  },
})
