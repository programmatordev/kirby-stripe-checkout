<template>
	<k-field v-bind="field" :input="false" class="k-structure-field" @click.stop>
		<template v-if="editable" #options>
			<k-button-group layout="collapsed">
				<k-button
					:disabled="!canAdd"
					:responsive="true"
					:text="$t('add')"
					icon="add"
					size="xs"
					variant="filled"
					@click="$emit('add')"
				/>
				<k-button
					:title="$t('options')"
					:aria-label="$t('options')"
					icon="dots"
					size="xs"
					variant="filled"
					@click="$refs.menu.toggle()"
				/>
				<k-dropdown ref="menu" :options="menu" align-x="end" />
			</k-button-group>
		</template>

		<div
			class="k-stripe-checkout-synchronized-structure"
			:aria-busy="transitioning"
		>
			<k-box v-if="locked && translationHelp" theme="info" :text="translationHelp" />
			<k-validator :count="rows.length" :max="max" :required="field.required">
				<k-empty v-if="!rows.length" icon="list-bullet" v-on="canAdd ? { click: () => $emit('add') } : {}">
					{{ empty }}
				</k-empty>
				<template v-else>
					<k-table
						class="k-structure-field-table"
						:columns="columns"
						:disabled="field.disabled"
						:fields="fields"
						:options="rowOptions"
						:rows="rows"
						:sortable="editable && rows.length > 1"
						@cell="$emit('edit', $event.rowIndex, $event.columnIndex)"
						@input="$emit('input', $event)"
						@option="onOption"
					/>
					<footer v-if="canAdd">
						<k-button
							:title="$t('add')"
							icon="add"
							size="xs"
							variant="filled"
							@click="$emit('add')"
						/>
					</footer>
				</template>
			</k-validator>
			<slot />
		</div>
	</k-field>
</template>

<script>
// Native Structure inserts a blank row before opening the drawer and hardcodes its menu.
// The editors own drafts and presets while Kirby renders the controls and table previews.
export default {
	props: {
		field: Object,
		columns: Object,
		fields: Object,
		rows: Array,
		empty: String,
		locked: Boolean,
		transitioning: Boolean,
		translationHelp: String,
		max: Number,
		extraActions: Array,
		deleteAllText: String
	},
	emits: ["add", "edit", "input", "remove"],
	computed: {
		editable() {
			return !this.field.disabled && !this.locked;
		},
		canAdd() {
			return this.editable && (!this.max || this.rows.length < this.max);
		},
		menu() {
			return [
				{ click: () => this.$emit("add"), disabled: !this.canAdd, icon: "add", text: this.$t("add") },
				...(this.extraActions ?? []),
				{ click: this.removeAll, disabled: !this.rows.length, icon: "trash", text: this.$t("delete.all") }
			];
		},
		rowOptions() {
			if (this.field.disabled) {
				return [];
			}

			const options = [{ click: "edit", icon: "edit", text: this.$t("edit") }];

			if (this.editable) {
				options.push("-", { click: "remove", icon: "trash", text: this.$t("delete") });
			}

			return options;
		}
	},
	methods: {
		onOption(action, row, index) {
			if (action === "edit") {
				this.$emit("edit", index);
			} else if (action === "remove") {
				this.$emit("remove", row._id);
			}
		},
		removeAll() {
			this.$panel.dialog.open({
				component: "k-remove-dialog",
				props: {
					text: this.deleteAllText ?? this.$t("field.structure.delete.confirm.all")
				},
				on: {
					submit: () => {
						this.$emit("input", []);
						this.$panel.dialog.close();
					}
				}
			});
		}
	}
};
</script>

<style>
.k-stripe-checkout-synchronized-structure > .k-box {
	margin-bottom: var(--spacing-2);
}

.k-stripe-checkout-synchronized-structure[aria-busy="true"] {
	visibility: hidden;
}
</style>
