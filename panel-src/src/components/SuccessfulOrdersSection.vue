<script>
const translationPrefix = "programmatordev.stripe-checkout";

export default {
	mixins: ["section"],
	data() {
		return {
			columns: {},
			isLoading: true,
			hasError: false,
			rows: [],
			viewAllUrl: null
		};
	},
	computed: {
		buttons() {
			if (this.rows.length === 0 || this.hasError) {
				return [];
			}

			return [{
				link: this.viewAllUrl,
				text: this.$t(`${translationPrefix}.overview.successfulOrders.viewAll`)
			}];
		}
	},
	watch: {
		timestamp() {
			// Kirby signals a model update through the section timestamp, so refresh the custom list here.
			this.fetch();
		}
	},
	mounted() {
		this.fetch();
	},
	methods: {
		async fetch() {
			try {
				const { columns, rows, viewAllUrl } = await this.load();
				this.columns = columns;
				this.rows = rows;
				this.viewAllUrl = viewAllUrl;
				this.hasError = false;
			} catch {
				this.hasError = true;
			} finally {
				this.isLoading = false;
			}
		}
	}
};
</script>

<template>
	<k-section
		v-if="isLoading === false"
		:buttons="buttons"
		:headline="$t('programmatordev.stripe-checkout.overview.successfulOrders.title')"
	>
		<k-box
			v-if="hasError"
			:html="false"
			:text="$t('programmatordev.stripe-checkout.orders.index.error')"
			icon="alert"
			theme="negative"
		/>
		<k-empty v-else-if="rows.length === 0" icon="cart">
			{{ $t('programmatordev.stripe-checkout.overview.successfulOrders.empty') }}
		</k-empty>
		<k-table v-else :columns="columns" :index="false" :rows="rows" />
	</k-section>
</template>
