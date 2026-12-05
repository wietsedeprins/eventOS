/**
 * Self-hosted fonts for the branding preview (@fontsource: no request to a third-party font
 * service). Loaded on demand, only the latin regular and bold cuts.
 */
const loaders: Record<string, () => Promise<unknown>> = {
  inter: () => Promise.all([import('@fontsource/inter/latin-400.css'), import('@fontsource/inter/latin-700.css')]),
  roboto: () => Promise.all([import('@fontsource/roboto/latin-400.css'), import('@fontsource/roboto/latin-700.css')]),
  open_sans: () => Promise.all([import('@fontsource/open-sans/latin-400.css'), import('@fontsource/open-sans/latin-700.css')]),
  lato: () => Promise.all([import('@fontsource/lato/latin-400.css'), import('@fontsource/lato/latin-700.css')]),
  montserrat: () => Promise.all([import('@fontsource/montserrat/latin-400.css'), import('@fontsource/montserrat/latin-700.css')]),
  poppins: () => Promise.all([import('@fontsource/poppins/latin-400.css'), import('@fontsource/poppins/latin-700.css')]),
  merriweather: () => Promise.all([import('@fontsource/merriweather/latin-400.css'), import('@fontsource/merriweather/latin-700.css')]),
  playfair_display: () => Promise.all([import('@fontsource/playfair-display/latin-400.css'), import('@fontsource/playfair-display/latin-700.css')]),
}

const loaded = new Set<string>()

export function loadFont(key: string | null | undefined): void {
  if (!key || loaded.has(key) || !loaders[key]) return
  loaded.add(key)
  loaders[key]().catch(() => loaded.delete(key))
}
