<template>
	<k-stripe-checkout-synchronized-structure
		:field="$props"
		:locked="technicalLocked"
		:transitioning="languageTransitioning"
		:translation-help="$t('programmatordev.stripe-checkout.customFields.translationHelp')"
		:columns="columns"
		:fields="tableFields"
		:max="3"
		:rows="rows"
		:empty="$t('programmatordev.stripe-checkout.customFields.empty')"
		@add="add"
		@edit="(index, column) => open(localValue[index], column)"
		@input="updateRows"
		@remove="requestRemoval"
	/>
</template>

<script>
import { drawerFields, drawerOptions, resolveStableId, stableId, structureLanguage, translatedRows } from "../synchronized-structure.js";

const emptyValue = () => [];

export default {
	props: {
		disabled: Boolean,
		help: String,
		icon: String,
		label: String,
		name: String,
		required: Boolean,
		serverTechnicalLocked: {
			type: Boolean,
			default: false
		},
		type: {
			type: String,
			default: "stripe-checkout-custom-fields"
		},
		value: {
			type: Array,
			default: emptyValue
		}
	},
	emits: ["input"],
	data() {
		return {
			localValue: this.$helper.object.clone(this.value)
		};
	},
	computed: {
		...structureLanguage,
		columns() {
			return {
				label: {
					label: this.$t("programmatordev.stripe-checkout.customFields.label.label"),
					mobile: true,
					type: "text"
				},
				type: {
					label: this.$t("programmatordev.stripe-checkout.customFields.type.label"),
					type: "text"
				},
				required: {
					label: this.$t("programmatordev.stripe-checkout.customFields.required.label"),
					type: "toggle"
				}
			};
		},
		tableFields() {
			return {
				required: {
					disabled: this.technicalLocked,
					text: [this.$t("no"), this.$t("yes")]
				}
			};
		},
		drawerId() {
			return `${this.name ?? "stripe-checkout-custom-fields"}-row`;
		},
		rows() {
			return this.localValue.map(row => ({
				_id: row.id,
				label: row.label,
				required: row.required,
				type: this.typeLabel(row.type)
			}));
		}
	},
	watch: {
		value: {
			deep: true,
			handler(value) {
				this.localValue = this.$helper.object.clone(value);
			}
		}
	},
	methods: {
		add() {
			if (this.localValue.length >= 3 || this.technicalLocked || this.disabled) {
				return;
			}
			const id = stableId();

			// The immutable synchronization ID also serves as the hidden Stripe/order key.
			this.open({
				defaultValue: null,
				id,
				key: id,
				label: "",
				maximumLength: null,
				minimumLength: null,
				options: [],
				required: false,
				type: "text"
			});
		},
		emit() {
			this.$emit("input", this.$helper.object.clone(this.localValue));
		},
		fields(row, column) {
			const technicalDisabled = this.technicalLocked || this.disabled;
			const dropdownOptions = {
				columns: {
					value: {
						label: this.$t("programmatordev.stripe-checkout.customFields.option.value.label"),
						mobile: true,
						type: "text",
						width: "1/2"
					},
					label: {
						label: this.$t("programmatordev.stripe-checkout.customFields.option.label.label"),
						mobile: true,
						type: "text",
						width: "1/2"
					}
				},
				duplicate: false,
				empty: this.$t("programmatordev.stripe-checkout.customFields.options.empty"),
				fields: {
					value: {
						disabled: technicalDisabled,
						help: this.$t("programmatordev.stripe-checkout.customFields.option.value.help"),
						label: this.$t("programmatordev.stripe-checkout.customFields.option.value.label"),
						maxlength: 100,
						name: "value",
						pattern: "[a-z0-9]{1,100}",
						required: true,
						type: "text"
					},
					label: {
						label: this.$t("programmatordev.stripe-checkout.customFields.option.label.label"),
						maxlength: 100,
						name: "label",
						required: this.technicalLocked === false,
						type: "text"
					}
				},
				label: this.$t("programmatordev.stripe-checkout.customFields.options.label"),
				max: this.technicalLocked ? row.options.length : 200,
				min: this.technicalLocked ? row.options.length : 1,
				name: "options",
				required: true,
				sortable: this.technicalLocked === false,
				type: this.technicalLocked
					? "stripe-checkout-synchronized-structure-rows"
					: "structure",
				when: {
					type: "dropdown"
				}
			};
			const fields = {
				label: {
					label: this.$t("programmatordev.stripe-checkout.customFields.label.label"),
					maxlength: 50,
					name: "label",
					required: this.technicalLocked === false,
					type: "text"
				},
				type: {
					disabled: technicalDisabled,
					label: this.$t("programmatordev.stripe-checkout.customFields.type.label"),
					name: "type",
					options: ["text", "numeric", "dropdown"].map(type => ({
						text: this.typeLabel(type),
						value: type
					})),
					required: true,
					type: "select"
				},
				required: {
					disabled: technicalDisabled,
					label: this.$t("programmatordev.stripe-checkout.customFields.required.label"),
					name: "required",
					type: "toggle"
				},
				...this.lengthFields("text", technicalDisabled),
				...this.lengthFields("numeric", technicalDisabled),
				defaultValue: {
					disabled: technicalDisabled,
					label: this.$t("programmatordev.stripe-checkout.customFields.defaultValue.label"),
					maxlength: 255,
					name: "defaultValue",
					type: "text"
				},
				options: dropdownOptions
			};

			return drawerFields(this, fields, column);
		},
		isComplete(row) {
			if (this.technicalLocked) {
				return true;
			}

			return /^[a-z0-9]{1,200}$/.test(row.key) &&
				typeof row.label === "string" &&
				row.label.trim() !== "" &&
				["text", "numeric", "dropdown"].includes(row.type) &&
				(row.type !== "dropdown" || (
					row.options.length > 0 &&
					row.options.every(option =>
						/^[a-z0-9]{1,100}$/.test(option.value) &&
						typeof option.label === "string" &&
						option.label.trim() !== ""
					)
				));
		},
		lengthFields(type, disabled) {
			const suffix = type.charAt(0).toUpperCase() + type.slice(1);

			return {
				[`minimumLength${suffix}`]: {
					disabled,
					label: this.$t(`programmatordev.stripe-checkout.customFields.minimumLength.${type}`),
					max: 255,
					min: 1,
					name: `minimumLength${suffix}`,
					type: "number",
					when: {
						type
					},
					width: "1/2"
				},
				[`maximumLength${suffix}`]: {
					disabled,
					label: this.$t(`programmatordev.stripe-checkout.customFields.maximumLength.${type}`),
					max: 255,
					min: 1,
					name: `maximumLength${suffix}`,
					type: "number",
					when: {
						type
					},
					width: "1/2"
				}
			};
		},
		open(row, column, replace = false) {
			const index = this.localValue.findIndex(item => item.id === row.id);
			const optionIds = new Map(row.options.map(option => [option.id, option.id]));

			this.$panel.drawer.open({
				component: "k-form-drawer",
				id: this.drawerId,
				on: {
					input: value => this.updateFromForm(row, this.rowFromForm(row, value, optionIds))
				},
				props: {
					disabled: this.disabled,
					fields: this.fields(row, column),
					icon: "list-bullet",
					options: drawerOptions({
						index,
						count: this.localValue.length,
						translate: this.$t,
						navigate: offset => this.open(this.localValue[index + offset], null, true),
						remove: this.technicalLocked || this.disabled ? null : () => this.requestRemoval(row.id)
					}),
					title: row.label || this.$t("programmatordev.stripe-checkout.customFields.add"),
					value: this.toFormValue(row)
				},
				replace
			});
		},
		requestRemoval(id) {
			if (this.technicalLocked || this.disabled) {
				return;
			}

			this.$panel.dialog.open({
				component: "k-remove-dialog",
				props: {
					text: this.$t("programmatordev.stripe-checkout.customFields.removalWarning")
				},
				on: {
					submit: () => {
						this.localValue = this.localValue.filter(row => row.id !== id);
						this.emit();
						this.$panel.dialog.close();
						this.$panel.drawer.close(this.drawerId);
					}
				}
			});
		},
		updateRows(rows) {
			if (this.technicalLocked || this.disabled) {
				return;
			}

			// Kirby emits preview rows for both reordering and inline toggles.
			// Only the order and Required flag can change here. Keep the original keys, types and dropdown choices.
			const current = new Map(this.localValue.map(row => [row.id, row]));
			this.localValue = rows.map(row => ({
				...current.get(row._id),
				required: row.required
			}));
			this.emit();
		},
		toFormValue(row) {
			return {
				defaultValue: row.defaultValue,
				label: row.label,
				maximumLengthNumeric: row.maximumLength,
				maximumLengthText: row.maximumLength,
				minimumLengthNumeric: row.minimumLength,
				minimumLengthText: row.minimumLength,
				options: row.options.map(option => ({
					_id: option.id,
					label: option.label,
					value: option.value
				})),
				required: row.required,
				type: row.type
			};
		},
		typeLabel(type) {
			return this.$t(`programmatordev.stripe-checkout.customFields.type.${type}`);
		},
		rowFromForm(row, value, optionIds) {
			const submittedOptions = Array.isArray(value.options) ? value.options : [];

			if (this.technicalLocked) {
				return {
					...row,
					label: value.label ?? "",
					options: translatedRows(row.options, submittedOptions)
				};
			}

			const type = value.type ?? row.type;
			const lengthSuffix = type.charAt(0).toUpperCase() + type.slice(1);
			const options = submittedOptions.map(option => ({
				id: resolveStableId(option._id, optionIds),
				label: option.label ?? "",
				value: option.value ?? ""
			}));

			return {
				...row,
				defaultValue: value.defaultValue || null,
				label: value.label ?? "",
				maximumLength: type === "dropdown" ? null : value[`maximumLength${lengthSuffix}`] || null,
				minimumLength: type === "dropdown" ? null : value[`minimumLength${lengthSuffix}`] || null,
				options: type === "dropdown" ? options : [],
				required: value.required === true,
				type
			};
		},
		updateFromForm(row, updated) {
			// Avoid sending incomplete new drawer rows into Kirby's live form.
			if (this.isComplete(updated) === false) {
				return;
			}

			const index = this.localValue.findIndex(item => item.id === row.id);

			if (index === -1) {
				this.localValue.push(updated);
			} else {
				this.localValue.splice(index, 1, updated);
			}

			this.emit();
		}
	}
};
</script>
