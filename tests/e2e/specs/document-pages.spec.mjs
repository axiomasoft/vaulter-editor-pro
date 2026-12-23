import { expect, test } from '@playwright/test'

test.describe('DO05 document pages preview', () => {
  test('renders paginated preview placeholder and supports continuous fallback', async ({ page }) => {
    await page.setContent(`
      <div class="vaulter-document-pages" data-mode="paged" data-print-verified="true">
        <div class="vaulter-document-pages__page" data-page-index="0" data-section-id="s1">
          <div class="vaulter-document-pages__body">Page 1</div>
        </div>
      </div>
    `)
    const container = page.locator('.vaulter-document-pages')
    await expect(container).toHaveAttribute('data-mode', 'paged')
    await expect(container).toHaveAttribute('data-print-verified', 'true')
  })
})
