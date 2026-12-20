/** What each program needs to connect. The key stands for itself until there is one. */
export const placeholder = 'A_SUA_CHAVE'

const json = value => JSON.stringify(value, null, 2)
const bearer = key => `Bearer ${key || placeholder}`

export const programs = [
  {
    key: 'claude-code', label: 'Claude Code', hint: 'Corra no terminal, uma só vez.',
    text: (address, key) => `claude mcp add --transport http --scope user gestlab ${address} --header "Authorization: ${bearer(key)}"`,
  },
  {
    key: 'cursor', label: 'Cursor', hint: 'Junte ao ficheiro ~/.cursor/mcp.json.',
    text: (address, key) => json({ mcpServers: { gestlab: { url: address, headers: { Authorization: bearer(key) } } } }),
  },
  {
    key: 'vscode', label: 'VS Code', hint: 'Junte ao ficheiro mcp.json do utilizador.',
    text: (address, key) => json({ servers: { gestlab: { type: 'http', url: address, headers: { Authorization: bearer(key) } } } }),
  },
  {
    key: 'other', label: 'Outro', hint: 'Serve a qualquer programa que fale MCP por HTTP.',
    text: (address, key) => `Endereço: ${address}\nCabeçalho: Authorization: ${bearer(key)}`,
  },
]

export const states = {
  active: { label: 'Activo', tone: 'ok' },
  expired: { label: 'Expirou', tone: 'neutral' },
  // The person behind it lost the permission, the laboratory or the account.
  blocked: { label: 'Sem efeito', tone: 'bad' },
}

export const outcomeTones = { done: 'ok', running: 'run', refused: 'wait', failed: 'bad' }

export const validityLabel = days => (days === 365 ? '1 ano' : days % 30 === 0 && days < 365 ? `${days / 30} ${days === 30 ? 'mês' : 'meses'}` : `${days} dias`)

/** The arguments of a request on one line, the way they were asked. */
export function asked(args, limit = 120) {
  const line = Object.entries(args ?? {}).filter(([, value]) => value !== null && value !== '')
    .map(([name, value]) => `${name}: ${typeof value === 'object' ? JSON.stringify(value) : value}`).join(' · ')
  return line.length > limit ? `${line.slice(0, limit - 1)}…` : line
}
