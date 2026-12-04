import { errorMessage, organizationStatusLabels, type Item, type Organization, type OrganizationStatus } from '@eventos/web-core'
import { useConfirm, useToast } from '@eventos/web-ui'
import { api } from './api'
import { organizationTransitionLabels, transitionNeedsReason } from './access'

/**
 * Asks for confirmation (and a reason when suspending or closing), changes the organization's
 * status and reports the outcome. Returns the updated organization, or null when cancelled/failed.
 */
export function useOrganizationStatus() {
  const { confirm } = useConfirm()
  const toast = useToast()

  return async function change(organization: Pick<Organization, 'id' | 'name'>, target: OrganizationStatus): Promise<Organization | null> {
    const needsReason = transitionNeedsReason(target)
    const messages: Partial<Record<OrganizationStatus, string>> = {
      active: `${organization.name} kan daarna alle functies gebruiken.`,
      suspended: `Leden van ${organization.name} kunnen gegevens nog lezen maar niets meer wijzigen.`,
      closed: `${organization.name} wordt definitief gesloten. Dit kan niet ongedaan gemaakt worden.`,
    }
    const result = await confirm({
      title: `${organizationTransitionLabels[target] ?? target}: ${organization.name}`,
      message: messages[target] ?? '',
      confirmLabel: organizationTransitionLabels[target],
      tone: target === 'active' ? 'primary' : 'danger',
      reason: needsReason ? { label: 'Reden (wordt gelogd en aan de organisatie getoond)', required: true } : { label: 'Opmerking (optioneel)', required: false },
    })
    if (!result.confirmed) return null

    try {
      const updated = (await api.post<Item<Organization>>(`/admin/organizations/${organization.id}/status`, {
        status: target,
        reason: result.reason || null,
      })).data
      toast.success(`${organization.name}: ${organizationStatusLabels[updated.status].toLowerCase()}.`)
      return updated
    } catch (e) {
      toast.error(errorMessage(e))
      return null
    }
  }
}
