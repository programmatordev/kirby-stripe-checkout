<script>
import { createRequestSequence } from "../request-sequence.js";

const translationPrefix = "programmatordev.stripe-checkout.overview";

export default {
	mixins: ["section"],
	data() {
		return {
			isLoading: true,
			hasError: false,
			loadRequests: createRequestSequence(),
			stats: [],
			sections: {}
		};
	},
	watch: {
		timestamp() {
			// Kirby signals a model update through the section timestamp, so refresh the Overview here.
			this.fetch();
		}
	},
	mounted() {
		this.fetch();
	},
	methods: {
		buttons(section, name) {
			if (section.rows.length === 0) {
				return [];
			}

			return [{
				link: section.viewAllUrl,
				text: this.sectionLabel(name, "viewAll")
			}];
		},
		async fetch() {
			const isCurrent = this.loadRequests.start();

			try {
				const { sections, stats } = await this.load();

				if (!isCurrent()) {
					return;
				}

				this.stats = stats;
				this.sections = sections;
				this.hasError = false;
			} catch {
				if (isCurrent()) {
					this.hasError = true;
				}
			} finally {
				if (isCurrent()) {
					this.isLoading = false;
				}
			}
		},
		sectionLabel(name, key) {
			return this.$t(`${translationPrefix}.${name}.${key}`);
		}
	}
};
</script>

<template>
	<div v-if="isLoading === false">
		<k-section v-if="hasError" :headline="$t('error')">
			<k-box
				:html="false"
				:text="$t('programmatordev.stripe-checkout.orders.index.error')"
				icon="alert"
				theme="negative"
			/>
		</k-section>
		<template v-else>
			<k-section :headline="sectionLabel('stats', 'title')">
				<k-stats :reports="stats" />
			</k-section>
			<k-section
				v-for="(section, name) in sections"
				:key="name"
				:buttons="buttons(section, name)"
				:headline="sectionLabel(name, 'title')"
			>
				<k-empty v-if="section.rows.length === 0" icon="cart">
					{{ sectionLabel(name, 'empty') }}
				</k-empty>
				<k-table v-else :columns="section.columns" :index="false" :rows="section.rows" />
			</k-section>
		</template>
	</div>
</template>
