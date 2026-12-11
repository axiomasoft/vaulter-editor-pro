import { Node } from '@tiptap/core'

declare module '@tiptap/core' {
  interface Commands<ReturnType> {
    pageBreak: {
      setPageBreak: () => ReturnType
    }
  }
}

export const VaulterPageBreak = Node.create({
  name: 'pageBreak',
  group: 'block',
  atom: true,
  selectable: true,
  draggable: true,

  parseHTML() {
    return [
      { tag: 'div[data-vaulter-page-break]' },
      { tag: 'hr[data-vaulter-page-break]' },
    ]
  },

  renderHTML() {
    return [
      'div',
      {
        'data-vaulter-page-break': 'true',
        class: 'vaulter-page-break',
        style: 'page-break-after: always; break-after: page;',
      },
    ]
  },

  addCommands() {
    return {
      setPageBreak:
        () =>
        ({ commands }) =>
          commands.insertContent({ type: this.name }),
    }
  },
})
