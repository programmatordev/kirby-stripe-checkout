<script>
export default {
	// Settings may be read-only while the operator still has permission to run Diagnostics actions.
	inheritAttrs: false,
	props: {
		sections: Array,
		summary: Object
	},
	data() {
		return {
			requestingEndpoint: null
		};
	},
	computed: {
		displaySections() {
			// Derive button props here so request state updates already-loaded item actions reactively.
			return this.sections.map(section => ({
				...section,
				items: section.items.map(item => ({
					...item,
					buttons: this.itemButtons(item)
				}))
			}));
		}
	},
	methods: {
		itemButtons(item) {
			return (item.buttons ?? []).map(button => {
				if (!button.endpoint) {
					return button;
				}

				const { endpoint, successMessage, ...props } = button;
				const isRequesting = this.requestingEndpoint !== null;

				return {
					...props,
					disabled: props.disabled || isRequesting,
					icon: this.requestingEndpoint === endpoint ? "loader" : props.icon,
					click: () => this.request(endpoint, successMessage)
				};
			});
		},
		async request(endpoint, successMessage) {
			if (this.requestingEndpoint !== null) {
				return;
			}

			try {
				this.requestingEndpoint = endpoint;
				await this.$panel.post(endpoint);
				await this.$panel.act({ message: successMessage, reload: true });
			} catch (error) {
				this.$panel.error(error);
			} finally {
				this.requestingEndpoint = null;
			}
		}
	}
};
</script>

<template>
	<k-section :headline="summary.headline">
		<!-- Kirby's System view uses this class to color themed stat labels. -->
		<k-stats class="k-system-info" :reports="summary.reports" size="medium" />
	</k-section>

	<k-section
		v-for="section in displaySections"
		:key="section.name"
		:buttons="section.action ? [section.action] : []"
		:headline="section.headline"
	>
		<k-items :items="section.items" />
	</k-section>
</template>
