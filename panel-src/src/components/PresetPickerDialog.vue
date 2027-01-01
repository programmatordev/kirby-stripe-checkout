<template>
	<k-dialog
		class="k-model-picker-dialog"
		size="medium"
		:submit-button="$t('import')"
		:disabled="!selected.length"
		@submit="submit"
	>
		<header class="k-model-picker-dialog-header">
			<k-dialog-search
				class="k-model-picker-dialog-search"
				:value="query"
				@search="query = $event ?? ''"
			/>
		</header>
		<k-collection
			:empty="{ icon: 'search', text: $t('search.results.none') }"
			:help="help"
			:items="items"
			:selected="selected"
			selecting
			layout="list"
			@select="selected = $event"
		/>
	</k-dialog>
</template>

<script>
export default {
	name: "PresetPickerDialog",
	props: {
		presets: Array,
		help: String
	},
	emits: ["submit"],
	data() {
		return { query: "", selected: [] };
	},
	computed: {
		items() {
			// Keep IDs tied to the full preset list when search hides selected rows.
			const items = this.presets.map((preset, id) => ({ id, text: preset.label }));
			return this.$helper.array.search(items, this.query);
		}
	},
	methods: {
		submit() {
			if (this.selected.length) {
				this.$emit("submit", this.selected.map(id => this.presets[id]));
			}
		}
	}
};
</script>
