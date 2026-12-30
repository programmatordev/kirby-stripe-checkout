<script>
import { drawerOptions } from "../synchronized-structure.js";

/**
 * Keeps a nested Structure list fixed while allowing its translated fields to use Kirby's native editor and drawer behavior.
 */
export default {
	extends: "k-structure-field",
	computed: {
		options() {
			return this.disabled
				? []
				: [{
					click: "edit",
					icon: "edit",
					text: this.$t("edit")
				}];
		}
	},
	methods: {
		open(item, field, replace = false) {
			const index = this.findIndex(item);

			if (index === -1) {
				return false;
			}

			this.stopSelecting();
			this.$panel.drawer.open({
				component: "k-form-drawer",
				id: this.id,
				on: {
					input: value => {
						const current = this.findIndex(item);

						if (current === -1) {
							return;
						}

						this.items[current] = value;
						this.save();
					}
				},
				props: {
					disabled: this.disabled,
					fields: this.form(field),
					icon: this.icon ?? "list-bullet",
					options: drawerOptions({
						index,
						count: this.items.length,
						translate: this.$t,
						navigate: offset => this.navigate(item, offset)
					}),
					title: this.label,
					value: item
				},
				replace
			});
		}
	}
};
</script>

<style>
.k-field-type-stripe-checkout-synchronized-structure-rows > .k-field-header > .k-button-group {
	display: none;
}
</style>
