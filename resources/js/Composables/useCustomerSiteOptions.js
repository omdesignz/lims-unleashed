import { useHttp } from '@inertiajs/vue3';
import { effectScope, onScopeDispose, ref, watch } from 'vue';
import { createCustomerSiteLoader } from './useCommercialDocumentOptions';

export function useCustomerSiteOptions(form, party = 'customer_id', site = 'warehouse_id', endpoint = 'warehouses.getWarehouse') {
    const loadingWarehouses = ref(false);
    const createHttp = () => {
        const scope = effectScope(true);
        const http = scope.run(() => useHttp({ customer_id: null, q: '' }));
        return { http, dispose: () => scope.stop() };
    };
    const customerId = () => form[party]?.value;
    const loader = createCustomerSiteLoader(createHttp, customerId,
        () => route(endpoint),
        (message) => message ? form.setError(site, message) : form.clearErrors(site),
        (loading) => { loadingWarehouses.value = loading; });
    watch(customerId, () => {
        form[site] = null;
        loader.load('', (options) => { form[site] ??= options[0] ?? null; });
    }, { flush: 'sync' });
    onScopeDispose(loader.dispose);

    return { loadWarehouses: loader.load, loadingWarehouses };
}
