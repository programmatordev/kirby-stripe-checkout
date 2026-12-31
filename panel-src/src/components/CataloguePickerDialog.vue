<template>
	<k-dialog
		class="k-model-picker-dialog"
		size="large"
		:submit-button="!showProducts"
		:disabled="!canSubmit"
		@submit="submit"
	>
		<header class="k-page-picker-navigation">
			<k-button
				:disabled="!product || refreshing"
				:title="$t('back')"
				icon="angle-left"
				size="sm"
				variant="filled"
				@click="navigate()"
			/>
			<k-headline>{{ product?.text ?? $t(`${translationPrefix}.dialogTitle`) }}</k-headline>
		</header>

		<header class="k-model-picker-dialog-header">
			<k-dialog-search
				class="k-model-picker-dialog-search"
				:value="query"
				@search="search"
			/>
			<k-button
				:disabled="loading || refreshing"
				:title="$t(`${translationPrefix}.refresh`)"
				:icon="refreshing ? 'loader' : 'refresh'"
				size="lg"
				variant="filled"
				@click="refresh"
			/>
		</header>

		<k-collection
			:empty="empty"
			:items="items"
			:link="false"
			:pagination="pagination ? { align: 'center', dropdown: false, ...pagination } : false"
			:selected="selectedId ? [selectedId] : []"
			:selecting="!showProducts"
			layout="list"
			selectmode="single"
			:sortable="false"
			@item="navigate"
			@select="selectedId = $event[0]"
			@paginate="fetch($event.page)"
		>
			<template v-if="showProducts" #options="{ item }">
				<k-button
					:disabled="refreshing"
					:title="$t('open')"
					icon="angle-right"
					@click.stop="navigate(item)"
				/>
			</template>
		</k-collection>
	</k-dialog>
</template>

<script>
import { createRequestSequence } from "../request-sequence.js";

export default {
	name: "CataloguePickerDialog",
	props: {
		endpoint: String,
		queryParameter: String,
		translationPrefix: String,
		value: String
	},
	emits: ["fetched", "refreshed", "submit"],
	data() {
		return {
			items: [],
			loading: false,
			pagination: null,
			product: null,
			query: "",
			refreshing: false,
			requests: createRequestSequence(),
			searchTimeout: null,
			selectedId: this.queryParameter === "price" ? "" : this.value
		};
	},
	computed: {
		showProducts() {
			return this.queryParameter === "price" && !this.product;
		},
		canSubmit() {
			return Boolean(this.selectedId) && !this.loading && !this.refreshing;
		},
		empty() {
			if (this.loading) {
				return { icon: "loader", text: this.$t("loading") };
			}

			if (this.query.trim()) {
				return { icon: "search", text: this.$t("search.results.none") };
			}

			if (this.showProducts) {
				return { icon: "box", text: this.$t(`${this.translationPrefix}.emptyProducts`) };
			}

			if (this.product) {
				return { icon: "money", text: this.$t(`${this.translationPrefix}.emptyProductPrices`) };
			}

			return { icon: "tag", text: this.$t(`${this.translationPrefix}.emptyCatalogue`) };
		}
	},
	mounted() {
		this.fetch();
	},
	beforeUnmount() {
		clearTimeout(this.searchTimeout);
		this.requests.invalidate();
		this.requests.invalidate("refresh");
	},
	methods: {
		navigate(product = null) {
			// Clicking the row bypasses the disabled navigation button.
			if (this.refreshing) {
				return;
			}

			return this.fetch(1, product);
		},
		search(query) {
			this.query = query ?? "";
			this.pagination = null;
			// A previous search can finish during the debounce delay.
			this.requests.invalidate();
			this.loading = true;
			clearTimeout(this.searchTimeout);
			this.searchTimeout = setTimeout(() => this.fetch(), 200);
		},
		async fetch(page = 1, product = this.product) {
			clearTimeout(this.searchTimeout);
			const isCurrent = this.requests.start();
			const navigating = product !== this.product;
			const params = { page, search: navigating ? "" : this.query };

			if (product) {
				params.view = "prices";
				params.product = product.id;
			} else if (this.queryParameter === "price") {
				params.view = "products";
			}

			try {
				this.loading = true;
				const response = await this.$api.get(this.endpoint, params);

				if (!isCurrent()) {
					return;
				}

				// Switch levels with the rows so a failed request leaves the current selection usable.
				if (navigating) {
					this.product = product;
					this.query = "";
					this.selectedId = "";
				}

				this.items = response.data;
				this.pagination = response.pagination;

				if (this.product && !this.selectedId && this.items.some(item => item.id === this.value)) {
					this.selectedId = this.value;
				}

				this.$emit("fetched", response.catalogue);
			} catch (error) {
				if (isCurrent()) {
					this.$panel.error(error);
				}
			} finally {
				if (isCurrent()) {
					this.loading = false;
				}
			}
		},
		async refresh() {
			if (this.refreshing || this.loading) {
				return;
			}

			// A search or page change can hide a valid selection.
			// Keep the lookup by ID independent of requests for visible rows.
			const isCurrent = this.requests.start("refresh");

			try {
				this.refreshing = true;
				const { catalogue } = await this.$api.post(this.endpoint);

				if (!isCurrent()) {
					return;
				}

				if (catalogue.status !== "ready") {
					this.$emit("fetched", catalogue);
					this.$panel.notification.error(this.$t(`${this.translationPrefix}.${catalogue.status}`));
					return;
				}

				// The old rows may no longer be eligible while the refreshed page loads.
				this.items = [];
				this.$panel.notification.success(this.$t(`${this.translationPrefix}.refreshSuccess`));
				this.$emit("refreshed", catalogue);
				this.fetch(this.pagination?.page);

				const selectedId = this.selectedId;

				if (!selectedId) {
					return;
				}

				const selected = await this.$api.get(this.endpoint, {
					view: "selected",
					[this.queryParameter]: selectedId
				});

				if (isCurrent() && this.selectedId === selectedId && !selected.data.some(item => item.id === selectedId)) {
					this.selectedId = "";
				}
			} catch (error) {
				if (isCurrent()) {
					this.$panel.error(error);
				}
			} finally {
				this.refreshing = false;
			}
		},
		submit() {
			if (this.canSubmit) {
				this.$emit("submit", this.selectedId);
			}
		}
	}
};
</script>
