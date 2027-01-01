<template>
	<ul class="k-stripe-checkout-order-state-preview k-tags-field-preview k-tags">
		<li v-for="status in value" :key="status.key">
			<k-tag
				element="div"
				:text="status.text"
				:theme="status.theme"
			/>
		</li>
	</ul>
</template>

<script>
export default {
	props: {
		value: {
			type: Array,
			required: true
		}
	}
};
</script>

<style>
/* Keep refund and dispute indicators visible instead of collapsing them into a count. */
.k-stripe-checkout-order-state-preview.k-tags {
	flex-wrap: wrap;
}

.k-stripe-checkout-order-state-preview > li {
	min-width: 0;
}
</style>
