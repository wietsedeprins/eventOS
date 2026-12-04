import type { RouteLocationRaw } from 'vue-router'
import type { IconName } from './icons'

export interface SelectOption {
  value: string
  label: string
  disabled?: boolean
}

export interface NavItem {
  label: string
  to: RouteLocationRaw
  icon: IconName
  /** Only highlight on an exact route match. */
  exact?: boolean
}

export interface TableColumn {
  key: string
  label: string
  class?: string
  align?: 'left' | 'right'
  /** Hidden on small screens. */
  hideOnMobile?: boolean
}

export interface DescriptionItem {
  label: string
  value: string | number | null | undefined
}
