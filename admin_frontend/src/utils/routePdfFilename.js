/**
 * Build a download filename from the route display name.
 * Mirrors backend RouteCompletionPdfRenderer::suggestedFilename.
 *
 * @param {string|null|undefined} routeName
 * @param {number|string|null|undefined} routeId
 * @returns {string}
 */
export function routeCompletionPdfFilename(routeName, routeId = null) {
  const slug = String(routeName ?? '')
    .trim()
    .replace(/[^\p{L}\p{N}\-_]+/gu, '_')
    .replace(/^_+|_+$/g, '')

  if (slug) {
    return `${slug}.pdf`
  }

  return routeId != null ? `route_${routeId}.pdf` : 'route.pdf'
}
