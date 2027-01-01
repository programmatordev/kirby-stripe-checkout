import CustomFieldsField from "./components/CustomFieldsField.vue";
import DiagnosticsSection from "./components/DiagnosticsSection.vue";
import OptionsField from "./components/OptionsField.vue";
import SynchronizedStructure from "./components/SynchronizedStructure.vue";
import SynchronizedStructureRowsField from "./components/SynchronizedStructureRowsField.vue";
import VariantValuePreview from "./components/VariantValuePreview.vue";
import StripePriceField from "./components/StripePriceField.vue";
import ShippingZonesField from "./components/ShippingZonesField.vue";
import TaxCodeField from "./components/TaxCodeField.vue";
import CataloguePickerDialog from "./components/CataloguePickerDialog.vue";
import PresetPickerDialog from "./components/PresetPickerDialog.vue";
import MoneyPreview from "./components/MoneyPreview.vue";
import OrdersSection from "./components/OrdersSection.vue";
import OrderStatusField from "./components/OrderStatusField.vue";
import OrderStatusPreview from "./components/OrderStatusPreview.vue";
import OverviewSection from "./components/OverviewSection.vue";

panel.plugin("programmatordev/stripe-checkout", {
	components: {
		"k-stripe-checkout-catalogue-picker-dialog": CataloguePickerDialog,
		"k-stripe-checkout-preset-picker-dialog": PresetPickerDialog,
		"k-stripe-checkout-money-field-preview": MoneyPreview,
		"k-stripe-checkout-synchronized-structure": SynchronizedStructure,
		// Kirby resolves this preview from the stripe-checkout-order-state column type in OrderTable.
		"k-stripe-checkout-order-state-field-preview": OrderStatusPreview,
		"k-stripe-checkout-variant-value-field-preview": VariantValuePreview
	},
	fields: {
		"stripe-checkout-custom-fields": CustomFieldsField,
		"stripe-checkout-synchronized-structure-rows": SynchronizedStructureRowsField,
		"stripe-checkout-options": OptionsField,
		"stripe-checkout-order-status": OrderStatusField,
		"stripe-checkout-price": StripePriceField,
		"stripe-checkout-shipping-zones": ShippingZonesField,
		"stripe-checkout-tax-code": TaxCodeField
	},
	sections: {
		"stripe-checkout-diagnostics": DiagnosticsSection,
		"stripe-checkout-orders": OrdersSection,
		"stripe-checkout-overview": OverviewSection
	}
});
