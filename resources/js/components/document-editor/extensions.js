// MF-5 — Core document editor : the nodes that hide the engine's tokens. A field is a chip with a readable name
// (« Nom du salarié »), a conditional clause a readable marker (« Seulement si : type de contrat = CDD »), a page break
// a visible line. Each serialises to what the generation engine already reads (`{{ key }}`, `{{#if …}}`), wrapped in a
// span that keeps the document editable : what is saved is still a plain template, nothing new for the PDF renderer.
import { Node, mergeAttributes } from '@tiptap/core'


export const DocField = Node.create({
  name: 'docField',
  group: 'inline',
  inline: true,
  atom: true,
  selectable: true,
  draggable: true,

  addOptions() {
    return { labelFor: key => key }
  },

  addAttributes() {
    return { key: { default: null, parseHTML: el => el.getAttribute('data-field'), renderHTML: a => ({ 'data-field': a.key }) } }
  },

  parseHTML() {
    return [{ tag: 'span[data-field]' }]
  },

  renderHTML({ node, HTMLAttributes }) {
    return ['span', mergeAttributes(HTMLAttributes, { class: 'lz-doc-field' }), `{{ ${node.attrs.key} }}`]
  },

  renderText({ node }) {
    return `{{ ${node.attrs.key} }}`
  },

  addNodeView() {
    return ({ node }) => {
      const dom = document.createElement('span')

      dom.className = 'lz-doc-field'
      dom.contentEditable = 'false'
      dom.textContent = this.options.labelFor(node.attrs.key)
      dom.setAttribute('data-field', node.attrs.key)

      return { dom }
    }
  },
})

export const DocClause = Node.create({
  name: 'docClause',
  group: 'inline',
  inline: true,
  atom: true,
  selectable: true,

  addOptions() {
    return { labelFor: token => token }
  },

  addAttributes() {
    return { token: { default: '', parseHTML: el => el.getAttribute('data-clause'), renderHTML: a => ({ 'data-clause': a.token }) } }
  },

  parseHTML() {
    return [{ tag: 'span[data-clause]' }]
  },

  renderHTML({ node, HTMLAttributes }) {
    return ['span', mergeAttributes(HTMLAttributes, { class: 'lz-doc-clause' }), `{{${node.attrs.token}}}`]
  },

  renderText({ node }) {
    return `{{${node.attrs.token}}}`
  },

  addNodeView() {
    return ({ node }) => {
      const dom = document.createElement('span')
      const kind = node.attrs.token.startsWith('#if') ? 'if' : node.attrs.token === 'else' ? 'else' : 'end'

      dom.className = `lz-doc-clause lz-doc-clause--${kind}`
      dom.contentEditable = 'false'
      dom.textContent = this.options.labelFor(node.attrs.token)

      return { dom }
    }
  },
})

export const PageBreak = Node.create({
  name: 'pageBreak',
  group: 'block',
  atom: true,

  parseHTML() {
    return [{ tag: 'div[data-page-break]' }]
  },

  renderHTML() {
    return ['div', { 'data-page-break': '', 'style': 'page-break-after: always' }]
  },

  addCommands() {
    return { setPageBreak: () => ({ commands }) => commands.insertContent({ type: this.name }) }
  },
})

/**
 * A template saved before this editor holds its tokens as plain text : they become chips and markers here (outside
 * those already wrapped), so no technical token is ever shown.
 */
export function tokensToNodes(html) {
  if (!html || !html.includes('{{'))
    return html || ''
  const doc = new DOMParser().parseFromString(`<body>${html}</body>`, 'text/html')
  const walker = doc.createTreeWalker(doc.body, NodeFilter.SHOW_TEXT)
  const texts = []
  while (walker.nextNode()) {
    const n = walker.currentNode
    if (n.nodeValue.includes('{{') && !n.parentElement.closest('[data-field],[data-clause]'))
      texts.push(n)
  }
  for (const n of texts) {
    const frag = doc.createDocumentFragment()
    const parts = n.nodeValue.split(/(\{\{[^}]*\}\})/g)
    for (const part of parts) {
      const clause = part.match(/^\{\{(#if [^}]+|else|\/if)\}\}$/)
      const field = part.match(/^\{\{ *([\w.]+) *\}\}$/)
      if (clause) {
        const s = doc.createElement('span')

        s.setAttribute('data-clause', clause[1].trim())
        s.textContent = part
        frag.appendChild(s)
      }
      else if (field) {
        const s = doc.createElement('span')

        s.setAttribute('data-field', field[1])
        s.textContent = part
        frag.appendChild(s)
      }
      else if (part) {
        frag.appendChild(doc.createTextNode(part))
      }
    }
    n.parentNode.replaceChild(frag, n)
  }

  return doc.body.innerHTML
}
