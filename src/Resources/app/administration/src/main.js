/* Blokbay Crypto Subscriptions: list of subscriptions in Orders > Crypto subscriptions. */

const { Component, Module, Mixin } = Shopware;

function blokbayApi() {
    const client = Shopware.Application.getContainer('init').httpClient;
    const headers = () => ({ Authorization: `Bearer ${Shopware.Service('loginService').getToken()}`, 'Content-Type': 'application/json' });
    return {
        get: (url) => client.get(url, { headers: headers() }).then((r) => r.data),
        post: (url, body) => client.post(url, body || {}, { headers: headers() }).then((r) => r.data),
    };
}

Component.register('blokbay-subscriptions-list', {
    template: `
<sw-page class="blokbay-subscriptions-list">
    <template #smart-bar-header><h2>{{ $t('blokbay-subscriptions.title') }}</h2></template>
    <template #smart-bar-actions>
        <mt-button variant="secondary" @click="load">{{ $t('blokbay-subscriptions.refresh') }}</mt-button>
    </template>
    <template #content>
        <div style="padding: 24px; max-width: 1200px">
            <mt-card :title="$t('blokbay-subscriptions.title')" :is-loading="loading">
                <p style="margin-bottom: 16px">{{ $t('blokbay-subscriptions.intro') }}</p>
                <p v-if="!loading && rows.length === 0">{{ $t('blokbay-subscriptions.empty') }}</p>
                <div v-else style="overflow-x: auto">
                    <table style="width: 100%; border-collapse: collapse; font-size: 14px">
                        <thead>
                            <tr style="text-align: left; border-bottom: 1px solid #d1d9e0">
                                <th style="padding: 8px">{{ $t('blokbay-subscriptions.col.subscription') }}</th>
                                <th style="padding: 8px">{{ $t('blokbay-subscriptions.col.customer') }}</th>
                                <th style="padding: 8px">{{ $t('blokbay-subscriptions.col.status') }}</th>
                                <th style="padding: 8px">{{ $t('blokbay-subscriptions.col.amount') }}</th>
                                <th style="padding: 8px">{{ $t('blokbay-subscriptions.col.next') }}</th>
                                <th style="padding: 8px">{{ $t('blokbay-subscriptions.col.renewal') }}</th>
                                <th style="padding: 8px">{{ $t('blokbay-subscriptions.col.actions') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="row in rows" :key="row.id" style="border-bottom: 1px solid #eef1f4; vertical-align: top">
                                <td style="padding: 8px"><strong>#{{ row.number }}</strong> {{ row.product }}<span v-if="row.quantity > 1"> x {{ row.quantity }}</span></td>
                                <td style="padding: 8px">{{ row.email }}</td>
                                <td style="padding: 8px">{{ $t('blokbay-subscriptions.status.' + row.status) }}</td>
                                <td style="padding: 8px">{{ row.amount }} {{ row.currency }} {{ $t('blokbay-subscriptions.period.' + row.period) }}<br>
                                    <small v-if="row.length > 0">{{ $t('blokbay-subscriptions.payments', { done: row.payments, total: row.length }) }}</small>
                                    <small v-else>{{ $t('blokbay-subscriptions.untilCancelled') }}</small>
                                </td>
                                <td style="padding: 8px">{{ row.next }}</td>
                                <td style="padding: 8px">
                                    <router-link v-if="row.renewalOrderId" :to="{ name: 'sw.order.detail', params: { id: row.renewalOrderId } }">{{ row.renewalNumber }}</router-link>
                                </td>
                                <td style="padding: 8px; white-space: nowrap">
                                    <mt-button v-if="row.canSend" size="small" variant="secondary" :disabled="busy" @click="sendLink(row)">{{ $t('blokbay-subscriptions.sendLink') }}</mt-button>
                                    <template v-if="row.canCancel">
                                        <mt-button v-if="confirmId !== row.id" size="small" variant="critical" :disabled="busy" @click="confirmId = row.id">{{ $t('blokbay-subscriptions.cancel') }}</mt-button>
                                        <span v-else>{{ $t('blokbay-subscriptions.cancelConfirm') }}
                                            <mt-button size="small" variant="critical" :disabled="busy" @click="cancel(row)">{{ $t('blokbay-subscriptions.cancel') }}</mt-button>
                                            <mt-button size="small" variant="secondary" @click="confirmId = null">&times;</mt-button>
                                        </span>
                                    </template>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                    <div v-if="total > limit" style="margin-top: 12px; display: flex; gap: 8px; align-items: center">
                        <mt-button size="small" variant="secondary" :disabled="page <= 1" @click="go(page - 1)">&lsaquo;</mt-button>
                        <span>{{ page }} / {{ Math.ceil(total / limit) }}</span>
                        <mt-button size="small" variant="secondary" :disabled="page >= Math.ceil(total / limit)" @click="go(page + 1)">&rsaquo;</mt-button>
                    </div>
                </div>
            </mt-card>
        </div>
    </template>
</sw-page>`,
    mixins: [Mixin.getByName('notification')],
    data() {
        return { rows: [], total: 0, page: 1, limit: 25, loading: false, busy: false, confirmId: null };
    },
    created() {
        this.load();
    },
    methods: {
        load() {
            this.loading = true;
            return blokbayApi().get(`_action/blokbay-subscriptions/list?page=${this.page}&limit=${this.limit}`)
                .then((d) => { this.rows = d.data || []; this.total = d.total || 0; })
                .catch(() => this.createNotificationError({ message: this.$t('blokbay-subscriptions.error') }))
                .finally(() => { this.loading = false; });
        },
        go(p) {
            this.page = p;
            this.load();
        },
        sendLink(row) {
            this.busy = true;
            blokbayApi().post(`_action/blokbay-subscriptions/${row.id}/send-link`)
                .then((d) => (d.ok ? this.createNotificationSuccess({ message: this.$t('blokbay-subscriptions.linkSent') }) : this.createNotificationError({ message: this.$t('blokbay-subscriptions.cannotChange') })))
                .catch(() => this.createNotificationError({ message: this.$t('blokbay-subscriptions.error') }))
                .finally(() => { this.busy = false; this.load(); });
        },
        cancel(row) {
            this.busy = true;
            this.confirmId = null;
            blokbayApi().post(`_action/blokbay-subscriptions/${row.id}/cancel`)
                .then((d) => (d.ok ? this.createNotificationSuccess({ message: this.$t('blokbay-subscriptions.cancelled') }) : this.createNotificationError({ message: this.$t('blokbay-subscriptions.cannotChange') })))
                .catch(() => this.createNotificationError({ message: this.$t('blokbay-subscriptions.error') }))
                .finally(() => { this.busy = false; this.load(); });
        },
    },
});

Module.register('blokbay-subscriptions', {
    type: 'plugin',
    name: 'blokbay-subscriptions',
    title: 'blokbay-subscriptions.title',
    description: 'blokbay-subscriptions.intro',
    color: '#A092F0',
    icon: 'regular-shopping-bag',
    routes: {
        list: { component: 'blokbay-subscriptions-list', path: 'list', meta: { privilege: 'order.viewer' } },
    },
    navigation: [{
        id: 'blokbay-subscriptions',
        label: 'blokbay-subscriptions.title',
        color: '#A092F0',
        path: 'blokbay.subscriptions.list',
        parent: 'sw-order',
        position: 100,
        privilege: 'order.viewer',
    }],
});
