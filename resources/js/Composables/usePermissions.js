import { computed } from 'vue'
import { usePage } from '@inertiajs/vue3'

export function usePermission() {
    const page = usePage()
    const names = items => new Set(Array.isArray(items)
        ? items.map(item => typeof item === 'string' ? item : item?.name ?? item?.value).filter(Boolean)
        : [])
    const roles = computed(() => names(page.props.auth?.user?.roles))
    const permissions = computed(() => names(page.props.auth?.user?.permissions))
    const hasRole = name => roles.value.has(name)
    const hasPermission = name => hasRole('admin') || (Array.isArray(name)
        ? name.some(key => permissions.value.has(key))
        : permissions.value.has(name))

    const canReceiveSamples = computed(() => Boolean(page.props.laboratory?.active_lab)
        && hasPermission('view_samples') && hasPermission('add_samples'))
    const canReadCatalogue = computed(() => hasPermission('view_iitems') || hasPermission('view_iequipments'))

    return { hasRole, hasPermission, canReceiveSamples, canReadCatalogue }
}
