<template>
	<k-field
		v-bind="$props"
		:input="false"
		class="k-stripe-checkout-catalogue-picker-field"
	>
		<template v-if="disabled === false" #options>
			<k-button
				:autofocus="autofocus"
				:responsive="true"
				:text="$t('select')"
				icon="checklist"
				size="xs"
				variant="filled"
				@click="open"
			/>
		</template>

		<k-validator :count="value ? 1 : 0" :required="required">
			<k-collection
				:empty="empty"
				:items="localSelected ? [localSelected] : []"
				:link="false"
				:sortable="false"
				layout="list"
				v-on="disabled || hydrating ? {} : { empty: open }"
				@item="open"
			>
				<template v-if="disabled === false" #options>
					<k-button
						:aria-label="$t('remove')"
						:title="$t('remove')"
						icon="remove"
						@click.stop="clear"
					/>
				</template>
			</k-collection>
		</k-validator>

		<k-box
			v-if="selectionWarning"
			:text="selectionWarning"
			theme="warning"
			class="k-stripe-checkout-catalogue-picker-field__status"
		/>

		<k-box
			v-if="statusText"
			:text="statusText"
			theme="warning"
			class="k-stripe-checkout-catalogue-picker-field__status"
		/>
	</k-field>
</template>

<script>
import { createRequestSequence } from "../request-sequence.js";

export default {
	name: "CataloguePickerField",
	props: {
		translationPrefix: { type: String, required: true },
		queryParameter: { type: String, required: true },
		referenceIcon: { type: String, required: true },
		configurationErrorCode: String,
		catalogue: {
			type: Object,
			default: () => ({ status: "empty" })
		},
		autofocus: Boolean,
		catalogueReadable: { type: Boolean, default: true },
		disabled: Boolean,
		endpoint: String,
		endpoints: {
			type: Object,
			default: () => ({})
		},
		help: String,
		icon: String,
		label: String,
		name: String,
		placeholder: String,
		required: Boolean,
		selected: Object,
		sourceInactive: Boolean,
		type: { type: String, required: true },
		value: {
			type: String,
			default: ""
		}
	},
	emits: ["input", "refreshed"],
	data() {
		const hydrating = Boolean(
			this.value &&
			!this.selected &&
			this.catalogueReadable &&
			(this.endpoint ?? this.endpoints.field)
		);

		return {
			localCatalogue: { ...this.catalogue },
			localSelected: this.selected ?? (hydrating ? null : this.fallback(this.value)),
			hydrating,
			hydrationRequests: createRequestSequence()
		};
	},
	computed: {
		selectionWarning() {
			return this.sourceInactive ? null : this.localSelected?.warning ?? null;
		},
		apiEndpoint() {
			return this.endpoint ?? this.endpoints.field;
		},
		empty() {
			// Kirby makes the empty state a button when the collection has an empty listener.
			// The template omits that listener for disabled and loading states.
			if (this.hydrating) {
				return { icon: "loader", text: this.$t("loading") };
			}

			return { icon: this.disabled ? "lock" : this.referenceIcon, text: this.emptyText };
		},
		emptyText() {
			if (this.sourceInactive) {
				return this.$t(`${this.translationPrefix}.emptyInactive`);
			}

			if (this.catalogueReadable === false) {
				return this.$t(`${this.translationPrefix}.denied`);
			}

			return this.placeholder ?? this.$t(`${this.translationPrefix}.emptySelection`);
		},
		statusText() {
			if (this.sourceInactive) {
				return null;
			}

			if (this.localCatalogue.status === "stale") {
				return this.$t(`${this.translationPrefix}.stale`);
			}

			if (this.localCatalogue.status === "error") {
				return this.$t(
					this.configurationErrorCode && this.localCatalogue.error === this.configurationErrorCode
						? `${this.translationPrefix}.configurationInvalid`
						: `${this.translationPrefix}.error`
				);
			}

			if (this.localSelected?.unavailable) {
				return this.$t(`${this.translationPrefix}.selectedUnavailable`);
			}

			return null;
		}
	},
	watch: {
		catalogue(value) {
			this.localCatalogue = { ...value };
		},
		selected(value) {
			if (value) {
				// Server-selected props can arrive with value and bypass hydration.
				// Supersede any earlier read before accepting their current facts.
				this.hydrationRequests.invalidate();
				this.localSelected = value;
				this.hydrating = false;
			}
		},
		value(value) {
			if (value !== this.localSelected?.id) {
				this.hydrate(value);
			}
		}
	},
	mounted() {
		if (this.hydrating) {
			this.hydrate(this.value);
		}
	},
	methods: {
		clear() {
			if (this.disabled) {
				return;
			}

			this.$emit("input", "");
		},
		fallback(value) {
			return value ? {
				id: value,
				icon: this.sourceInactive ? this.referenceIcon : "alert",
				info: value,
				text: this.$t(`${this.translationPrefix}.savedReference`),
				theme: this.sourceInactive ? undefined : "warning",
				unavailable: this.sourceInactive === false
			} : null;
		},
		async hydrate(value) {
			const isCurrent = this.hydrationRequests.start();

			if (!value) {
				this.hydrating = false;
				this.localSelected = null;
				return;
			}

			if (this.catalogueReadable === false || !this.apiEndpoint) {
				this.hydrating = false;
				this.localSelected = this.selected?.id === value ? this.selected : this.fallback(value);
				return;
			}

			try {
				this.hydrating = true;

				if (this.localSelected?.id !== value) {
					this.localSelected = null;
				}

				// Read-only translated fields can still show permitted cached facts.
				const response = await this.$api.get(this.apiEndpoint, {
					[this.queryParameter]: value,
					view: "selected"
				});

				// Drawers can switch variants before an earlier cache read finishes.
				if (!isCurrent()) {
					return;
				}

				if (response?.catalogue) {
					this.localCatalogue = response.catalogue;
				}

				this.localSelected = response?.data?.find(item => item.id === value)
					?? this.fallback(value);
			} catch (error) {
				if (isCurrent()) {
					this.localSelected = this.fallback(value);
				}
			} finally {
				if (isCurrent()) {
					this.hydrating = false;
				}
			}
		},
		updateCatalogue(catalogue, explicitRefresh = false) {
			const previous = this.localCatalogue.refreshedAt ?? 0;
			this.localCatalogue = catalogue;

			// Browsing can refresh an expired catalogue. Explicit refreshes can share a timestamp.
			if (explicitRefresh || (catalogue.status === "ready" && catalogue.refreshedAt > previous)) {
				this.$emit("refreshed");
				return this.hydrate(this.value);
			}
		},
		open() {
			if (this.disabled || !this.apiEndpoint) {
				return;
			}

			this.$panel.dialog.open({
				component: "k-stripe-checkout-catalogue-picker-dialog",
				props: {
					endpoint: this.apiEndpoint,
					queryParameter: this.queryParameter,
					translationPrefix: this.translationPrefix,
					value: this.value
				},
				on: {
					fetched: catalogue => this.updateCatalogue(catalogue),
					refreshed: catalogue => this.updateCatalogue(catalogue, true),
					submit: id => {
						this.$emit("input", id);
						this.$panel.dialog.close();

						// The value watcher handles new IDs. Reselecting the same ID can still change its preview.
						if (id === this.value) {
							this.hydrate(id);
						}
					}
				}
			});
		}
	}
};
</script>

<style>
.k-stripe-checkout-catalogue-picker-field:not([data-disabled="true"]) .k-item {
	cursor: pointer;
}

.k-stripe-checkout-catalogue-picker-field__status {
	margin-top: var(--spacing-2);
}
</style>
