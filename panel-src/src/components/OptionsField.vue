<template>
	<k-stripe-checkout-synchronized-structure
		:field="$props"
		:locked="technicalLocked"
		:transitioning="languageTransitioning"
		:columns="optionColumns"
		:rows="optionRows"
		:empty="emptyText"
		:extra-actions="presetActions"
		:delete-all-text="$t('programmatordev.stripe-checkout.options.removeAllWarning')"
		@add="addOption"
		@edit="(index, column) => openOption(localValue.options[index], column)"
		@input="updateOptions"
		@remove="requestRemoval"
	>
		<section
			v-if="localValue.variants.length"
			class="k-stripe-checkout-options-field__matrix"
		>
			<header class="k-stripe-checkout-options-field__matrix-header">
				<h3 class="k-label">
					{{ $t("programmatordev.stripe-checkout.options.matrix") }}
				</h3>
				<span class="k-stripe-checkout-options-field__matrix-count">
					{{ variantCountText }}
				</span>
			</header>

			<!-- Kirby caches the options column when the Edit slot disappears on a language switch. -->
			<k-table
				:key="variantsDisabled ? 'readonly' : 'editable'"
				class="k-stripe-checkout-options-field__variants-table"
				:columns="variantColumns"
				:disabled="variantsDisabled"
				:fields="variantTableFields"
				:index="false"
				:pagination="variantPages > 1 ? variantPagination : false"
				:rows="variantRows"
				:sortable="false"
				@cell="openVariantByRow($event.row, $event.columnIndex)"
				@input="updateVariantRows"
				@paginate="variantPage = $event.page"
			>
				<template v-if="!variantsDisabled" #options="{ row }">
					<k-button
						:aria-label="$t('edit')"
						:title="$t('edit')"
						icon="edit"
						@click="openVariantByRow(row)"
					/>
				</template>
			</k-table>
		</section>
	</k-stripe-checkout-synchronized-structure>
</template>

<script>
import { formatAmount } from "../money.js";
import { importPreset, reconcile } from "../product-options.js";
import { createRequestSequence } from "../request-sequence.js";
import { drawerFields, drawerOptions, resolveStableId, stableId, structureLanguage, translatedRows } from "../synchronized-structure.js";

const emptyValue = () => ({ options: [], variants: [] });

export default {
	props: {
		disabled: Boolean,
		endpoints: Object,
		help: String,
		icon: String,
		label: String,
		name: String,
		required: Boolean,
		type: {
			type: String,
			default: "stripe-checkout-options"
		},
		value: {
			type: Object,
			default: emptyValue
		},
		priceSource: {
			type: String,
			default: "kirby"
		},
		currency: {
			type: String,
			default: "EUR"
		},
		serverTechnicalLocked: {
			type: Boolean,
			default: false
		},
		productOptionPresets: {
			type: Array,
			default: () => []
		},
		pricesReadable: {
			type: Boolean,
			default: false
		},
		automaticTax: Boolean,
		taxCodesReadable: {
			type: Boolean,
			default: false
		}
	},
	emits: ["input"],
	data() {
		return {
			localValue: this.$helper.object.clone(this.value),
			localStripePriceItems: {},
			localTaxCodeItems: {},
			stripePriceRequests: createRequestSequence(),
			taxCodeRequests: createRequestSequence(),
			variantPage: 1,
			variantPageSize: 10
		};
	},
	computed: {
		...structureLanguage,
		taxCodeEnabled() {
			return this.automaticTax && this.priceSource === "kirby";
		},
		presetActions() {
			if (!this.productOptionPresets.length) {
				return [];
			}

			return [{
				click: () => this.openPresetPicker(),
				icon: "download",
				text: this.$t("programmatordev.stripe-checkout.options.importPresets")
			}];
		},
		emptyText() {
			if (this.technicalLocked || this.disabled) {
				return this.$t("field.structure.empty");
			}

			return this.$t(
				this.productOptionPresets.length
					? "programmatordev.stripe-checkout.options.emptyWithPresets"
					: "programmatordev.stripe-checkout.options.empty"
			);
		},
		optionColumns() {
			return {
				label: {
					label: this.$t("programmatordev.stripe-checkout.options.optionLabel"),
					mobile: true,
					type: "text",
					width: "1/3"
				},
				values: {
					label: this.$t("programmatordev.stripe-checkout.options.valuesLabel"),
					type: "structure"
				}
			};
		},
		optionDrawerId() {
			return `${this.name ?? "stripe-checkout-options"}-option`;
		},
		optionRows() {
			return this.localValue.options.map(option => ({
				_id: option.id,
				label: option.label,
				values: option.values
			}));
		},
		variantsDisabled() {
			return this.disabled || this.technicalLocked;
		},
		variantPages() {
			return Math.max(1, Math.ceil(this.localValue.variants.length / this.variantPageSize));
		},
		variantCountText() {
			const count = this.localValue.variants.length;

			return this.$t(
				count === 1
					? "programmatordev.stripe-checkout.options.count.one"
					: "programmatordev.stripe-checkout.options.count.many",
				{ count }
			);
		},
		variantColumns() {
			return {
				enabled: {
					align: "center",
					label: "",
					mobile: true,
					type: "toggle",
					width: "4rem"
				},
				combination: {
					label: this.$t("programmatordev.stripe-checkout.options.variantColumn"),
					mobile: true,
					type: "text"
				},
				sku: {
					label: this.$t("programmatordev.stripe-checkout.options.sku"),
					type: "text"
				},
				price: {
					after: this.priceSource === "kirby" ? this.currency : null,
					label: this.$t("programmatordev.stripe-checkout.options.price"),
					type: "stripe-checkout-variant-value"
				},
				...(this.taxCodeEnabled ? {
					taxCode: {
						label: this.$t("programmatordev.stripe-checkout.product.taxCode.label"),
						type: "stripe-checkout-variant-value"
					}
				} : {}),
				requiresShipping: {
					label: this.$t("programmatordev.stripe-checkout.options.shipping.label"),
					type: "stripe-checkout-variant-value"
				}
			};
		},
		variantDrawerId() {
			return `${this.name ?? "stripe-checkout-options"}-variant`;
		},
		variantPagination() {
			const offset = (this.variantPage - 1) * this.variantPageSize;

			return {
				align: "center",
				details: true,
				limit: this.variantPageSize,
				offset,
				page: this.variantPage,
				total: this.localValue.variants.length
			};
		},
		variantRows() {
			return this.visibleVariants
				.map(variant => ({
					_id: variant.id,
					combination: this.variantLabel(variant),
					enabled: variant.enabled,
					price: this.pricePreview(variant),
					taxCode: this.taxCodePreview(variant),
					requiresShipping: this.shippingPreview(variant.requiresShipping),
					sku: variant.sku || "–"
				}));
		},
		visibleVariants() {
			const offset = this.variantPagination.offset;

			return this.localValue.variants.slice(offset, offset + this.variantPageSize);
		},
		variantCatalogue() {
			if (!this.endpoints?.field) {
				return null;
			}

			if (this.priceSource === "stripe" && this.pricesReadable) {
				return {
					field: "stripePriceId",
					path: "prices",
					query: "prices",
					items: this.localStripePriceItems,
					requests: this.stripePriceRequests
				};
			}

			if (this.taxCodeEnabled && this.taxCodesReadable) {
				return {
					field: "taxCode",
					path: "tax-codes",
					query: "taxCodes",
					items: this.localTaxCodeItems,
					requests: this.taxCodeRequests
				};
			}

			return null;
		},
		visibleCatalogueIds() {
			if (!this.variantCatalogue) {
				return [];
			}

			const ids = this.visibleVariants.map(variant => variant[this.variantCatalogue.field]);
			return [...new Set(ids.filter(Boolean))];
		},
		variantTableFields() {
			return {
				enabled: {
					text: [
						this.$t("programmatordev.stripe-checkout.options.disabled"),
						this.$t("programmatordev.stripe-checkout.options.enabled")
					],
					type: "toggle"
				}
			};
		},
		inheritLabel() {
			return this.$t("programmatordev.stripe-checkout.options.inherit");
		},
		shippingOptions() {
			return [
				{ value: "inherit", text: this.inheritLabel },
				{ value: "yes", text: this.$t("programmatordev.stripe-checkout.options.shipping.yes") },
				{ value: "no", text: this.$t("programmatordev.stripe-checkout.options.shipping.no") }
			];
		}
	},
	watch: {
		visibleCatalogueIds: {
			immediate: true,
			handler(ids, previous = []) {
				const added = ids.filter(id => !previous.includes(id) && !this.variantCatalogue.items[id]);

				if (added.length) {
					return this.hydrateVariantPreviews(added);
				}
			}
		},
		value: {
			deep: true,
			handler(value) {
				this.localValue = this.$helper.object.clone(value);
				this.variantPage = Math.min(this.variantPage, this.variantPages);
			}
		}
	},
	methods: {
		emit() {
			this.$emit("input", this.$helper.object.clone(this.localValue));
		},
		reconcile() {
			this.localValue.variants = reconcile(
				this.localValue.options,
				this.localValue.variants
			);
			this.variantPage = Math.min(this.variantPage, this.variantPages);
			this.emit();
		},
		addOption() {
			this.openOption({
				id: stableId(),
				label: "",
				values: [{ id: stableId(), label: "" }]
			});
		},
		openPresetPicker() {
			this.$panel.dialog.open({
				component: "k-stripe-checkout-preset-picker-dialog",
				props: {
					presets: this.productOptionPresets,
					help: this.localValue.variants.length
						? this.$t("programmatordev.stripe-checkout.options.importWarning")
						: undefined
				},
				on: {
					submit: presets => {
						this.localValue.options.push(...presets.map(preset => importPreset(preset)));
						this.reconcile();
						this.$panel.dialog.close();
					}
				}
			});
		},
		optionFields(option, column) {
			const fields = {
				label: {
					label: this.$t("programmatordev.stripe-checkout.options.optionLabel"),
					name: "label",
					required: this.technicalLocked === false,
					type: "text"
				},
				values: {
					columns: {
						label: {
							label: this.$t("programmatordev.stripe-checkout.options.valueColumn"),
							mobile: true,
							width: "1/1"
						}
					},
					empty: this.$t("programmatordev.stripe-checkout.options.valuesEmpty"),
					fields: {
						label: {
							label: this.$t("programmatordev.stripe-checkout.options.valueLabel"),
							name: "label",
							required: this.technicalLocked === false,
							type: "text"
						}
					},
					label: this.$t("programmatordev.stripe-checkout.options.valuesLabel"),
					min: 1,
					name: "values",
					required: true,
					sortable: true,
					type: "structure"
				}
			};

			if (this.technicalLocked) {
				// Keep the familiar Structure editor while fixing its membership and order to the canonical default-language values.
				fields.values.duplicate = false;
				fields.values.max = option.values.length;
				fields.values.min = option.values.length;
				fields.values.sortable = false;
				fields.values.type = "stripe-checkout-synchronized-structure-rows";
			}

			return drawerFields(this, fields, column);
		},
		optionFormValue(option) {
			return {
				label: option.label,
				values: option.values.map(value => ({
					_id: value.id,
					label: value.label
				}))
			};
		},
		optionFromForm(option, value, valueIds) {
			return {
				...option,
				label: value.label ?? "",
				values: Array.isArray(value.values)
					? value.values.map(submittedValue => ({
						id: resolveStableId(submittedValue._id, valueIds),
						label: submittedValue.label ?? ""
					}))
					: []
			};
		},
		optionIsComplete(option) {
			return typeof option.label === "string" &&
				option.label.trim() !== "" &&
				option.values.length > 0 &&
				option.values.every(value => typeof value.label === "string" && value.label.trim() !== "");
		},
		openOption(option, column, replace = false) {
			const index = this.localValue.options.findIndex(item => item.id === option.id);
			const valueIds = new Map(option.values.map(value => [value.id, value.id]));

			this.$panel.drawer.open({
				component: "k-form-drawer",
				id: this.optionDrawerId,
				on: {
					input: value => this.updateOptionFromForm(option, value, valueIds)
				},
				props: {
					disabled: this.disabled,
					fields: this.optionFields(option, column),
					icon: "list-bullet",
					options: drawerOptions({
						index,
						count: this.localValue.options.length,
						translate: this.$t,
						navigate: offset => this.openOption(this.localValue.options[index + offset], null, true),
						remove: this.technicalLocked || this.disabled ? null : () => this.requestRemoval(option.id)
					}),
					title: option.label || this.$t("programmatordev.stripe-checkout.options.addOption"),
					value: this.optionFormValue(option)
				},
				replace
			});
		},
		updateOptions(rows) {
			if (this.technicalLocked || this.disabled) {
				return;
			}

			const options = new Map(this.localValue.options.map(option => [option.id, option]));
			this.localValue.options = rows
				.map(row => options.get(row._id))
				.filter(Boolean);
			this.reconcile();
		},
		updateOptionFromForm(option, value, valueIds) {
			const index = this.localValue.options.findIndex(item => item.id === option.id);

			if (this.technicalLocked) {
				this.localValue.options[index] = {
					...option,
					label: value.label ?? "",
					values: translatedRows(option.values, value.values)
				};
				this.emit();
				return;
			}

			const updated = this.optionFromForm(option, value, valueIds);

			// Keep incomplete drawer drafts local so Kirby never receives a temporarily invalid option while the merchant is still editing it.
			if (this.optionIsComplete(updated) === false) {
				return;
			}

			if (index === -1) {
				this.localValue.options.push(updated);
			} else {
				this.localValue.options.splice(index, 1, updated);
			}

			this.reconcile();
		},
		openVariant(variant, column, replace = false) {
			const index = this.localValue.variants.findIndex(item => item.id === variant.id);

			this.$panel.drawer.open({
				component: "k-form-drawer",
				id: this.variantDrawerId,
				on: {
					input: value => this.updateVariantFromForm(variant, value)
				},
				props: {
					disabled: this.variantsDisabled,
					fields: this.variantFields(column),
					icon: "list-bullet",
					options: drawerOptions({
						index,
						count: this.localValue.variants.length,
						translate: this.$t,
						navigate: offset => this.openVariant(this.localValue.variants[index + offset], null, true)
					}),
					title: this.variantLabel(variant),
					value: this.variantFormValue(variant)
				},
				replace
			});
		},
		openVariantByRow(row, column) {
			const variant = this.localValue.variants.find(variant => variant.id === row._id);

			if (variant) {
				this.openVariant(variant, column);
			}
		},
		pricePreview(variant) {
			const value = this.priceSource === "kirby" ? variant.price : variant.stripePriceId;
			const inherited = value === null || value === "";

			if (inherited === false && this.priceSource === "stripe") {
				return {
					inherited: false,
					item: this.localStripePriceItems[value] ?? {
						icon: "alert",
						info: value,
						text: this.$t("programmatordev.stripe-checkout.prices.savedReference"),
						theme: "warning"
					}
				};
			}

			return {
				inherited,
				text: inherited ? this.inheritLabel : this.formatPrice(value)
			};
		},
		taxCodePreview(variant) {
			if (!variant.taxCode) {
				return {
					inherited: true,
					text: this.inheritLabel
				};
			}

			return {
				inherited: false,
				item: this.localTaxCodeItems[variant.taxCode] ?? {
					icon: "alert",
					text: this.$t("programmatordev.stripe-checkout.taxCodes.savedReference"),
					info: variant.taxCode,
					theme: "warning"
				}
			};
		},
		formatPrice(value) {
			return formatAmount(value, this.currency);
		},
		shippingLabel(value) {
			return this.shippingOptions.find(option => option.value === value)?.text ?? "";
		},
		shippingPreview(value) {
			return {
				inherited: value === "inherit",
				text: this.shippingLabel(value)
			};
		},
		updateVariantFromForm(variant, value) {
			const current = this.localValue.variants.find(item => item.id === variant.id);

			if (current === undefined) {
				return;
			}

			current.enabled = value.enabled === true;
			current.sku = value.sku || null;
			current.requiresShipping = value.requiresShipping;

			if (this.priceSource === "kirby") {
				current.price = typeof value.price === "string" && value.price !== ""
					? value.price
					: null;
			} else {
				current.stripePriceId = value.stripePriceId || null;
			}

			// A hidden field must not erase a dormant technical override.
			if (this.taxCodeEnabled && Object.hasOwn(value, "taxCode")) {
				current.taxCode = value.taxCode || null;
			}

			this.emit();
		},
		refreshVariantPreview(id) {
			// New references load when they become visible. Reselecting a known ID can change its metadata alone.
			if (id && (this.visibleCatalogueIds.includes(id) || this.variantCatalogue.items[id])) {
				return this.hydrateVariantPreviews([id]);
			}
		},
		reloadVariantPreviews() {
			const { field, items, requests } = this.variantCatalogue;
			const visible = this.visibleCatalogueIds;

			// A catalogue refresh affects every page, even if the picker is cancelled.
			for (const variant of this.localValue.variants) {
				const id = variant[field];

				if (id && !visible.includes(id)) {
					requests.invalidate(id);
					delete items[id];
				}
			}

			if (visible.length) {
				return this.hydrateVariantPreviews(visible);
			}
		},
		async hydrateVariantPreviews(ids) {
			const { path, query, items, requests } = this.variantCatalogue;
			const reads = ids.map(id => ({ id, isCurrent: requests.start(id) }));

			try {
				const response = await this.$api.get(`${this.endpoints.field}/${path}`, {
					[query]: ids.join(","),
					view: "selected"
				});

				for (const { id, isCurrent } of reads) {
					// Per-ID freshness also permits concurrent reads of other table pages.
					if (!isCurrent()) {
						continue;
					}

					const item = response?.data?.find(item => item.id === id);

					if (item) {
						items[id] = item;
					} else {
						delete items[id];
					}
				}
			} catch (error) {
				// Keep the saved references visible when cached details are unavailable.
			}
		},
		updateVariantRows(rows) {
			const variants = new Map(this.localValue.variants.map(variant => [variant.id, variant]));

			for (const row of rows) {
				const variant = variants.get(row._id);

				if (variant) {
					variant.enabled = row.enabled === true;
				}
			}

			this.emit();
		},
		variantFields(column) {
			const fields = {
				enabled: {
					label: this.$t("programmatordev.stripe-checkout.options.active"),
					name: "enabled",
					text: [
						this.$t("programmatordev.stripe-checkout.options.disabled"),
						this.$t("programmatordev.stripe-checkout.options.enabled")
					],
					type: "toggle"
				},
				sku: {
					label: this.$t("programmatordev.stripe-checkout.options.sku"),
					name: "sku",
					type: "text"
				}
			};

			fields.price = {
				after: this.currency,
				disabled: this.priceSource !== "kirby",
				label: this.$t("programmatordev.stripe-checkout.options.price.kirbyLabel"),
				name: "price",
				pattern: "[0-9]+(?:\\.[0-9]+)?",
				placeholder: this.inheritLabel,
				type: "text"
			};

			fields.stripePriceId = {
				disabled: this.priceSource !== "stripe" || this.pricesReadable === false,
				catalogueReadable: this.pricesReadable,
				endpoint: `${this.endpoints.field}/prices`,
				label: this.$t("programmatordev.stripe-checkout.options.price.stripeLabel"),
				name: "stripePriceId",
				placeholder: this.inheritLabel,
				sourceInactive: this.priceSource !== "stripe",
				type: "stripe-checkout-price"
			};

			if (this.taxCodeEnabled) {
				fields.taxCode = {
					disabled: !this.taxCodesReadable,
					catalogueReadable: this.taxCodesReadable,
					endpoint: `${this.endpoints.field}/tax-codes`,
					label: this.$t("programmatordev.stripe-checkout.product.taxCode.label"),
					name: "taxCode",
					placeholder: this.inheritLabel,
					type: "stripe-checkout-tax-code"
				};
			}

			fields.requiresShipping = {
				label: this.$t("programmatordev.stripe-checkout.options.shipping.label"),
				name: "requiresShipping",
				options: this.shippingOptions,
				required: true,
				type: "select"
			};

			if (this.variantCatalogue) {
				// Kirby's Form drawer emits the whole row. Only the picker can distinguish reselection from an unrelated edit.
				fields[this.variantCatalogue.field].onInput = this.refreshVariantPreview;
				fields[this.variantCatalogue.field].onRefreshed = this.reloadVariantPreviews;
			}

			if (column === "price" && this.priceSource === "stripe") {
				column = "stripePriceId";
			}

			return drawerFields(this, fields, column === "combination" ? null : column);
		},
		variantFormValue(variant) {
			return {
				enabled: variant.enabled,
				price: variant.price,
				requiresShipping: variant.requiresShipping,
				sku: variant.sku,
				stripePriceId: variant.stripePriceId,
				taxCode: variant.taxCode
			};
		},
		requestRemoval(id) {
			if (
				this.technicalLocked ||
				this.disabled ||
				this.localValue.options.some(option => option.id === id) === false
			) {
				return;
			}

			this.$panel.dialog.open({
				component: "k-remove-dialog",
				props: {
					text: this.$t("programmatordev.stripe-checkout.options.removalWarning")
				},
				on: {
					submit: () => {
						this.localValue.options = this.localValue.options.filter(
							option => option.id !== id
						);
						this.reconcile();
						this.$panel.dialog.close();
						this.$panel.drawer.close(this.optionDrawerId);
					}
				}
			});
		},
		variantLabel(variant) {
			return this.localValue.options
				.map(option => option.values.find(value => value.id === variant.selectedOptions[option.id])?.label)
				.filter(Boolean)
				.join(" / ");
		}
	}
};
</script>

<style>
.k-stripe-checkout-options-field__matrix {
	margin-top: var(--spacing-4);
	display: grid;
	gap: var(--spacing-2);
}

.k-stripe-checkout-options-field__matrix-header {
	display: flex;
	align-items: center;
	gap: var(--spacing-2);
}

.k-stripe-checkout-options-field__matrix-count {
	color: var(--color-text-dimmed);
	font-size: var(--text-xs);
}

/* Kirby distributes mobile columns evenly. Leave the remaining space for the combination. */
.k-stripe-checkout-options-field__variants-table[data-responsive="true"] [data-column-id="enabled"] {
	width: 4rem !important;
}

.k-stripe-checkout-options-field__variants-table td[data-column-id="enabled"] {
	cursor: default;
}

.k-stripe-checkout-options-field__variants-table td[data-column-id="enabled"] .k-toggle-field-preview {
	display: grid;
	place-items: center;
	height: 100%;
}

.k-stripe-checkout-options-field__variants-table td[data-column-id="enabled"] .k-choice-input input {
	top: 0;
}

.k-stripe-checkout-options-field__variants-table td[data-column-id="enabled"] .k-choice-input-label {
	/* Preserve the toggle's accessible text without adding visual table noise. */
	position: absolute;
	width: 1px;
	height: 1px;
	clip-path: inset(50%);
}
</style>
