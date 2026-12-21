export function apiError(failure: unknown) {
  const error = failure as { statusCode?: number, data?: { message?: string, errors?: Record<string, string[]> } }
  if (error?.statusCode === 429) return 'Trop de tentatives. Réessayez dans un instant.'
  if (error?.data?.errors) return Object.values(error.data.errors).flat().join('\n')
  return error?.data?.message || 'Le service est momentanément inaccessible.'
}
