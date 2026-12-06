<script>
import { createRequestSequence } from "../request-sequence.js";

const defaultFilters = () => ({
	attention: [],
	checkoutStatus: [],
	dispute: [],
	payment: [],
	refundStatus: []
});

const queryKeys = [
	"attention",
	"checkoutStatus",
	"dispute",
	"page",
	"payment",
	"refundStatus",
	"search"
];

const locationState = () => {
	const query = new URL(window.location.href).searchParams;
	const filters = defaultFilters();

	for (const key of Object.keys(filters)) {
		const value = query.get(key);

		if (value !== null) {
			filters[key] = value === "" ? [] : value.split(",");
		}
	}

	const page = Number.parseInt(query.get("page"), 10);

	return {
		filters,
		page: Number.isInteger(page) && page > 0 ? page : 1,
		searchterm: query.get("search")
	};
};

export default {
	extends: "k-pages-section",
	data() {
		const state = locationState();

		return {
			filters: state.filters,
			loadRequests: createRequestSequence(),
			pagination: { page: state.page },
			searching: Boolean(state.searchterm),
			searchterm: state.searchterm
		};
	},
	computed: {
		activeFilterCount() {
			return Object.values(this.filters)
				.filter(value => value.length > 0)
				.length;
		},
		// Orders expose their guarded operations on the detail view.
		// Native Page mutation dropdowns would contain only disabled actions.
		items() {
			return this.data;
		},
		buttons() {
			const buttons = [
				{
					click: this.onSearchToggle,
					icon: "search",
					responsive: true,
					text: this.$t("programmatordev.stripe-checkout.orders.index.search.label")
				}, {
					click: this.openFilters,
					icon: "filter",
					responsive: true,
					text: this.$t("programmatordev.stripe-checkout.orders.index.filters"),
					badge: this.activeFilterCount > 0
						? { text: this.activeFilterCount, theme: "notice" }
						: undefined
				}
			];

			if (this.activeFilterCount > 0) {
				buttons.push({
					click: this.clearFilters,
					icon: "cancel",
					responsive: true,
					text: this.$t("programmatordev.stripe-checkout.orders.index.clearFilters"),
					title: this.$t("programmatordev.stripe-checkout.orders.index.clearFilters")
				});
			}

			return buttons;
		},
		filterFields() {
			return {
				checkoutStatus: {
					label: this.$t("programmatordev.stripe-checkout.orders.fields.checkoutStatus"),
					options: this.filterOptions("checkout", [
						"complete",
						"open",
						"creating",
						"creation_uncertain",
						"creation_failed",
						"expired"
					]),
					type: "multiselect"
				},
				payment: {
					label: this.$t("programmatordev.stripe-checkout.orders.fields.paymentStatus"),
					options: this.filterOptions("payment", [
						"unpaid",
						"pending",
						"paid",
						"failed",
						"no_payment_required"
					]),
					type: "multiselect"
				},
				refundStatus: {
					label: this.$t("programmatordev.stripe-checkout.orders.fields.refundStatus"),
					options: this.filterOptions("refundFilter", [
						"none",
						"pending",
						"partial",
						"full",
						"failed"
					]),
					type: "multiselect"
				},
				dispute: {
					label: this.$t("programmatordev.stripe-checkout.orders.index.dispute.label"),
					options: this.filterOptions("disputeFilter", [
						"none",
						"needs_response",
						"under_review",
						"resolved_favorable",
						"resolved_lost",
						"mixed"
					]),
					type: "multiselect"
				},
				attention: {
					label: this.$t("programmatordev.stripe-checkout.orders.index.attention.label"),
					options: this.filterOptions("attention", [
						"failed_events",
						"failed_hooks"
					]),
					type: "multiselect"
				}
			};
		}
	},
	methods: {
		applyFilters(filters) {
			this.filters = { ...defaultFilters(), ...filters };
			this.pagination.page = 1;
			this.$panel.drawer.close();
			this.reload();
		},
		filterOptions(group, values) {
			return values.map(value => ({
				text: this.$t(`programmatordev.stripe-checkout.orders.index.option.${group}.${value}`),
				value
			}));
		},
		async load(silent = false) {
			const isCurrent = this.loadRequests.start();
			const viewProps = this.$panel.view.props;
			const requestUrl = window.location.href;

			// Extend the native Pages request with the commerce filters it does not know about.
			this.isProcessing = true;
			this.error = null;

			if (silent === false) {
				this.isLoading = true;
			}

			try {
				const response = await this.$api.get(`${this.parent}/sections/${this.name}`, {
					...this.serializedFilters(),
					page: this.pagination.page,
					searchterm: this.searchterm
				});

				// Search, filtering and pagination can overlap and complete out of order.
				if (!isCurrent()) {
					return;
				}

				this.options = response.options;
				this.pagination = response.pagination;
				this.filters = response.filters;

				if (response.error) {
					this.data = [];
					this.error = response.error;
					return;
				}

				this.data = response.data;
				this.updateLocation(response.pagination.page, viewProps, requestUrl);
			} catch (error) {
				if (isCurrent()) {
					this.error = this.$t("programmatordev.stripe-checkout.orders.index.error");
				}
			} finally {
				if (isCurrent()) {
					this.isProcessing = false;
					this.isLoading = false;
				}
			}
		},
		openFilters() {
			this.$panel.drawer.open({
				component: "k-form-drawer",
				on: {
					input: filters => {
						this.$panel.drawer.props.value = filters;
					},
					submit: this.applyFilters
				},
				props: {
					fields: this.filterFields,
					icon: "filter",
					title: this.$t("programmatordev.stripe-checkout.orders.index.filters"),
					value: { ...this.filters }
				}
			});
		},
		clearFilters() {
			this.filters = defaultFilters();
			this.pagination.page = 1;
			this.reload();
		},
		serializedFilters() {
			return Object.fromEntries(
				Object.entries(this.filters).map(([key, value]) => [key, value.join(",")])
			);
		},
		updateLocation(page, viewProps, requestUrl) {
			// Kirby can replace a view at the same URL.
			// Browser history can change before Kirby has finished opening the next view.
			if (this.$panel.view.props !== viewProps || window.location.href !== requestUrl) {
				return;
			}

			if (viewProps.api !== this.parent || viewProps.tab?.name !== "orders") {
				return;
			}

			const url = new URL(requestUrl);
			const viewUrl = this.$panel.view.url();
			const tab = url.searchParams.get("tab");
			// A delayed search can start after Back changes the URL while Kirby is still loading the destination.
			if (url.pathname !== viewUrl.pathname) {
				return;
			}

			// Kirby can resolve Orders as the default tab before the URL names it explicitly.
			if (tab !== viewProps.tab.name && tab !== viewUrl.searchParams.get("tab")) {
				return;
			}

			for (const key of queryKeys) {
				url.searchParams.delete(key);
			}

			url.searchParams.set("tab", viewProps.tab.name);

			for (const [key, value] of Object.entries(this.filters)) {
				if (value.length > 0) {
					url.searchParams.set(key, value.join(","));
				}
			}

			if (this.searchterm) {
				url.searchParams.set("search", this.searchterm);
			}

			if (page > 1) {
				url.searchParams.set("page", page);
			}

			// Keep shared URLs aligned with the native section's asynchronous state.
			window.history.replaceState(window.history.state, "", url);
		}
	}
};
</script>

<style>
/* The native index is not a stable order identifier, and Collection reserves an empty options slot. */
.k-table:has(.k-table-index-column):has(.k-stripe-checkout-order-state-preview)
	:is(.k-table-index-column, .k-table-options-column) {
	display: none;
}

.k-table:has(.k-table-index-column):has(.k-stripe-checkout-order-state-preview)
	thead [data-column-id="title"] {
	border-start-start-radius: var(--rounded);
}

.k-table:has(.k-table-index-column):has(.k-stripe-checkout-order-state-preview)
	thead [data-column-id="total"] {
	border-start-end-radius: var(--rounded);
}

.k-table:has(.k-table-index-column):has(.k-stripe-checkout-order-state-preview)
	[data-column-id="total"] {
	border-inline-end: 0;
}

.k-table:has(.k-table-index-column):has(.k-stripe-checkout-order-state-preview)
	tbody tr:last-child [data-column-id="title"] {
	border-end-start-radius: var(--rounded);
}

.k-table:has(.k-table-index-column):has(.k-stripe-checkout-order-state-preview)
	tbody tr:last-child [data-column-id="total"] {
	border-end-end-radius: var(--rounded);
}

@container (max-width: 40rem) {
	/* Kirby hides columns on narrow screens, so restore the edge on the last visible data column. */
	.k-table:has(.k-stripe-checkout-order-state-preview)
		[data-column-id][data-mobile="true"]:not(:has(~ [data-column-id][data-mobile="true"])) {
		border-inline-end: 0;
	}

	.k-table:has(.k-stripe-checkout-order-state-preview)
		thead [data-column-id][data-mobile="true"]:not(:has(~ [data-column-id][data-mobile="true"])) {
		border-start-end-radius: var(--rounded);
	}

	.k-table:has(.k-stripe-checkout-order-state-preview)
		tbody tr:last-child [data-column-id][data-mobile="true"]:not(:has(~ [data-column-id][data-mobile="true"])) {
		border-end-end-radius: var(--rounded);
	}
}
</style>
