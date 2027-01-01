<script>
const prefix = "programmatordev.stripe-checkout.orders";

export default {
	// Kirby mounts the listing inside the Settings form. Search input must never become a Page edit.
	inheritAttrs: false,
	preserveListeners: false,
	props: {
		columns: Object,
		filterFields: Object,
		filters: Object,
		loadError: String,
		pagination: Object,
		resetSearchUrl: String,
		rows: Array,
		search: { type: String, default: "" }
	},
	data() {
		return {
			pendingSearch: null,
			searchInput: this.search || null
		};
	},
	computed: {
		searching() {
			return this.searchInput !== null;
		},
		searchTerm() {
			return this.searchInput?.trim() ?? "";
		},
		searchDisabled() {
			return this.$panel.isLoading && !this.pendingSearch;
		},
		activeFilterCount() {
			return Object.values(this.filters).filter(values => values.length > 0).length;
		},
		buttons() {
			const buttons = [{
				click: this.toggleSearch,
				disabled: this.searchDisabled,
				icon: this.searching ? "cancel" : "search",
				responsive: true,
				text: this.$t(prefix + (this.searching ? ".index.search.close" : ".index.search.label"))
			}, {
				click: this.openFilters,
				icon: "filter",
				responsive: true,
				text: this.$t(prefix + ".index.filters"),
				badge: this.activeFilterCount
					? { text: this.activeFilterCount, theme: "notice" }
					: undefined
			}];

			if (this.activeFilterCount) {
				buttons.push({
					click: () => this.navigate({ filters: {} }),
					icon: "cancel",
					responsive: true,
					text: this.$t(prefix + ".index.clearFilters")
				});
			}

			return buttons;
		},
		empty() {
			return this.$t(prefix + (this.search || this.activeFilterCount ? ".index.emptyFiltered" : ".index.empty"));
		}
	},
	watch: {
		"$panel.view.props"() {
			// Back can discard unfinished input even when only the filters changed.
			if (this.search !== this.searchTerm) {
				this.searchInput = this.search || null;
			}
		}
	},
	created() {
		this.applySearch = this.$helper.debounce(this.applySearch, 200);
	},
	methods: {
		navigate(change) {
			const { filters = this.filters, page = 1 } = change ?? {};
			const search = this.searchTerm;
			const query = {};

			for (const [key, values] of Object.entries(filters)) {
				if (values.length) {
					query[key] = values.join(",");
				}
			}

			if (search) {
				query.search = search;
			}

			if (page > 1 && search === this.search) {
				query.page = page;
			}

			const view = this.$panel.view;
			const navigation = this.$go(view.props.tab.link, { query });

			// Kirby cancels superseded view loads, but Back and Forward bypass view.load().
			// Cancel only this request so its response cannot overwrite the restored view.
			const { abortController } = view;
			const cancel = () => abortController.abort();
			this.$events.on("popstate", cancel);

			// Filter and page changes can carry a queued search term.
			// Typing may cancel only a search started with navigate() alone.
			this.pendingSearch = change ? null : abortController;

			return navigation.finally(() => {
				this.$events.off("popstate", cancel);

				if (this.pendingSearch === abortController) {
					this.pendingSearch = null;
				}
			});
		},
		updateSearch(value) {
			this.pendingSearch?.abort();
			this.searchInput = value ?? "";
			this.applySearch(this.$panel.view.props);
		},
		applySearch(viewProps) {
			// A tab change or history navigation can start during the debounce delay.
			if (this.$panel.isLoading || viewProps !== this.$panel.view.props) {
				return;
			}

			if (this.searching && this.searchTerm !== this.search) {
				return this.navigate();
			}
		},
		toggleSearch() {
			this.pendingSearch?.abort();
			this.searchInput = this.searching ? null : "";

			if (this.search) {
				return this.navigate();
			}
		},
		openFilters() {
			this.$panel.drawer.open({
				component: "k-form-drawer",
				on: {
					submit: filters => {
						this.$panel.drawer.close();
						this.navigate({ filters });
					}
				},
				props: {
					fields: this.filterFields,
					icon: "filter",
					title: this.$t(prefix + ".index.filters"),
					value: { ...this.filters }
				}
			});
		}
	}
};
</script>

<template>
	<k-section
		:headline="$t('programmatordev.stripe-checkout.orders.title')"
		:buttons="loadError ? [] : buttons"
	>
		<k-box v-if="loadError" icon="alert" theme="negative">
			<span>{{ loadError }}</span>
			<k-button
				v-if="resetSearchUrl"
				:link="resetSearchUrl"
				:text="$t('programmatordev.stripe-checkout.orders.index.search.reset')"
				icon="undo"
				size="xs"
				theme="passive"
				variant="filled"
			/>
		</k-box>
		<k-stack v-else gap="var(--spacing-2)">
			<div v-if="searching" @keydown.enter.prevent.stop @keydown.esc.stop="toggleSearch">
				<k-input
					:aria-label="$t('search')"
					:autofocus="true"
					:disabled="searchDisabled"
					:value="searchInput"
					icon="search"
					type="search"
					@input="updateSearch"
				/>
			</div>
			<k-table
				:columns="columns"
				:empty="empty"
				:index="false"
				:pagination="pagination"
				:rows="rows"
				@paginate="navigate"
			/>
		</k-stack>
	</k-section>
</template>
