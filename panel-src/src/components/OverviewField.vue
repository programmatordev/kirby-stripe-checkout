<script>
const translationPrefix = "programmatordev.stripe-checkout.overview";

export default {
	inheritAttrs: false,
	props: {
		loadError: String,
		sections: Object,
		stats: Array
	},
	methods: {
		buttons(section, name) {
			if (section.rows.length === 0) {
				return [];
			}

			return [{
				icon: "angle-right",
				link: section.viewAllUrl,
				responsive: true,
				text: this.sectionLabel(name, "viewAll")
			}];
		},
		sectionLabel(name, key) {
			return this.$t(`${translationPrefix}.${name}.${key}`);
		}
	}
};
</script>

<template>
	<k-section v-if="loadError" :headline="$t('error')">
		<k-box :html="false" :text="loadError" icon="alert" theme="negative" />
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
</template>
