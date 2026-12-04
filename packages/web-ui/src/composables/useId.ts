let counter = 0

/** Stable unique ids for label/input pairs. */
export function uniqueId(prefix = 'ui'): string {
  counter += 1
  return `${prefix}-${counter}`
}
