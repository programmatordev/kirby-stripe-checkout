import assert from "node:assert/strict";
import test from "node:test";

import { resolveStableId, stableId } from "../src/synchronized-structure.js";
import { componentOptions } from "./support/component-options.js";

test("generates compact stable identifiers without collisions", () => {
	const ids = Array.from({ length: 100 }, stableId);

	assert.ok(ids.every(id => /^[a-z0-9]{16}$/.test(id)));
	assert.equal(new Set(ids).size, ids.length);
});

test("maps temporary Structure identifiers to stable plugin identifiers", () => {
	const ids = new Map([["existing", "existing"]]);
	let generated = 0;
	const createId = () => `generated-${++generated}`;

	assert.equal(resolveStableId("existing", ids, createId), "existing");
	assert.equal(resolveStableId("temporary", ids, createId), "generated-1");
	assert.equal(resolveStableId("temporary", ids, createId), "generated-1");
	assert.equal(generated, 1);
});

async function editor(name, value) {
	const component = await componentOptions(name);
	const inputs = [];
	const drawers = [];
	const field = {
		...component.methods,
		value,
		disabled: false,
		technicalLocked: false,
		countryOptions: [],
		$t: key => ({ prev: "Anterior", next: "Próximo", delete: "Eliminar" })[key] ?? key,
		$helper: {
			field: { subfields: (_, fields) => fields },
			object: { clone: structuredClone }
		},
		$panel: { drawer: { open: drawer => drawers.push(drawer) } },
		$emit: (_, input) => inputs.push(input)
	};
	Object.assign(field, component.data.call(field));
	return { component, field, drawers, inputs };
}

test("shipping translations fix the option count while default zones allow up to five", async () => {
	const { field } = await editor("ShippingZonesField", []);

	for (let count = 1; count <= 5; count++) {
		const zone = { options: Array.from({ length: count }, (_, id) => ({ id })) };
		field.technicalLocked = true;
		const translated = field.fields(zone).options;
		assert.equal(translated.min, count);
		assert.equal(translated.max, count);
		assert.equal(translated.sortable, false);

		field.technicalLocked = false;
		const original = field.fields(zone).options;
		assert.equal(original.min, 1);
		assert.equal(original.max, 5);
	}
});

test("translated product labels can be cleared without changing the variant selection", async () => {
	const option = { id: "size", label: "Tamanho", values: [{ id: "small", label: "Pequeno" }] };
	const variants = [{ id: "shirt", selectedOptions: { size: "small" }, sku: "S" }];
	const { field, drawers, inputs } = await editor("OptionsField", { options: [option], variants });
	field.technicalLocked = true;
	field.openOption(field.localValue.options[0]);
	const { props, on } = drawers[0];
	assert.equal(props.fields.label.required, false);
	assert.equal(props.fields.values.fields.label.required, false);
	on.input({ label: "", values: [{ _id: "small", label: "" }] });
	assert.deepEqual(inputs[0], {
		options: [{ id: "size", label: "", values: [{ id: "small", label: "" }] }],
		variants
	});

	field.technicalLocked = false;
	field.openOption(option);
	assert.equal(drawers[1].props.fields.label.required, true);
	assert.equal(drawers[1].props.fields.values.fields.label.required, true);
	drawers[1].on.input({ label: "Size", values: [{ _id: "small", label: "" }] });
	assert.equal(inputs.length, 1);
});

test("translated custom fields apply labels by ID and keep dropdown values and order", async () => {
	const row = {
		id: "gift",
		type: "dropdown",
		label: "Gift",
		options: [{ id: "a", label: "Yes", value: "yes" }, { id: "b", label: "No", value: "no" }]
	};
	const { field, drawers, inputs } = await editor("CustomFieldsField", [row]);
	field.technicalLocked = true;
	field.open(field.localValue[0]);
	drawers[0].on.input({
		type: "text",
		label: "Oferta",
		options: [{ _id: "b", label: "Não", value: "changed" }, { _id: "extra", label: "Extra" }]
	});
	assert.deepEqual(inputs[0], [{
		...row,
		label: "Oferta",
		options: [row.options[0], { id: "b", label: "Não", value: "no" }]
	}]);
});

test("translated shipping edits keep rates intact and discard restores the original labels", async () => {
	const rate = { id: "standard", label: "Standard", amount: "5.00" };
	const zone = { id: "zone", name: "Europe", options: [rate] };
	const { component, field, drawers, inputs } = await editor("ShippingZonesField", [zone]);
	field.technicalLocked = true;
	field.open(field.localValue[0]);
	drawers[0].on.input({ name: "Changed", options: [{ _id: rate.id, label: "Normal", amount: "0" }] });
	assert.deepEqual(inputs[0], [{ ...zone, options: [{ ...rate, label: "Normal" }] }]);

	field.localValue[0].options[0].label = "Draft";
	assert.equal(inputs[0][0].options[0].label, "Normal");
	component.watch.value.handler.call(field, field.value);
	assert.equal(field.localValue[0].options[0].label, "Standard");
});

const editors = [
	["OptionsField", "openOption"],
	["CustomFieldsField", "open"],
	["ShippingZonesField", "open"]
];

for (const [component, open] of editors) {
	test(`${component} navigates between rows and only offers removal for existing editable rows`, async () => {
		const rows = ["first", "last"].map(id => ({ id, label: id, name: id, values: [], options: [], countries: [] }));
		const { field, drawers } = await editor(component, component === "OptionsField" ? { options: rows } : rows);
		const button = icon => drawers.at(-1).props.options.find(option => option.icon === icon);
		let removal;
		field.requestRemoval = id => { removal = id; };

		field[open](rows[0]);
		assert.equal(button("angle-left").title, "Anterior");
		assert.equal(button("angle-right").title, "Próximo");
		assert.equal(button("trash").title, "Eliminar");
		assert.equal(button("angle-left").disabled, true);
		assert.equal(button("angle-right").disabled, false);
		button("angle-right").click();
		assert.equal(drawers.at(-1).replace, true);
		assert.equal(drawers.at(-1).props.title, "last");
		assert.equal(button("angle-left").disabled, false);
		assert.equal(button("angle-right").disabled, true);
		button("trash").click();
		assert.equal(removal, "last");
		button("angle-left").click();
		assert.equal(drawers.at(-1).props.title, "first");

		field[open]({ ...rows[0], id: "draft" });
		assert.equal(button("trash"), undefined);
		assert.equal(button("angle-left").disabled, true);
		assert.equal(button("angle-right").disabled, true);

		for (const lock of ["disabled", "technicalLocked"]) {
			field[lock] = true;
			field[open](rows[0]);
			assert.equal(button("trash"), undefined);
			assert.equal(button("angle-right").disabled, false);
			field[lock] = false;
		}
	});
}

test("generated variants can be browsed without offering removal", async () => {
	const { methods } = await componentOptions("OptionsField");
	const variants = [{ id: "red", sku: "R" }, { id: "blue", sku: "B" }];
	let drawer;
	const field = {
		...methods,
		localValue: { options: [], variants },
		$t: key => key,
		variantFields: () => ({}),
		$panel: { drawer: { open: config => { drawer = config; } } }
	};

	field.openVariant(variants[0]);
	assert.equal(drawer.props.options.some(option => option.icon === "trash"), false);
	drawer.props.options.find(option => option.icon === "angle-right").click();
	assert.equal(drawer.props.value.sku, "B");
	assert.equal(drawer.replace, true);
});

test("fixed nested rows retain Structure navigation without offering removal", async () => {
	const { methods } = await componentOptions("SynchronizedStructureRowsField");
	const items = [{ _id: "first" }, { _id: "last" }];
	let drawer;
	let destination;
	const field = {
		...methods,
		items,
		$t: key => key,
		findIndex: item => items.indexOf(item),
		form: () => ({}),
		stopSelecting() {},
		navigate: (item, offset) => { destination = items[items.indexOf(item) + offset]; },
		$panel: { drawer: { open: config => { drawer = config; } } }
	};

	field.open(items[1]);
	assert.equal(drawer.props.options.some(option => option.icon === "trash"), false);
	drawer.props.options.find(option => option.icon === "angle-left").click();
	assert.equal(destination, items[0]);
});

test("reordering and toggling required keep the custom field key and dropdown choices", async () => {
	const gift = {
		id: "gift",
		key: "giftwrap",
		type: "dropdown",
		label: "Gift wrapping",
		options: [{ id: "yes", label: "Yes", value: "yes" }],
		required: false
	};
	const note = { id: "note", key: "message", type: "text", label: "Message", required: false };
	const { component, field, inputs } = await editor("CustomFieldsField", [gift, note]);
	const rows = component.computed.rows.call(field);
	rows[0].required = true;
	field.updateRows(rows.reverse());
	assert.deepEqual(inputs, [[note, { ...gift, required: true }]]);

	field.technicalLocked = true;
	field.updateRows(rows);
	assert.equal(inputs.length, 1);
});

test("clearing product options requires confirmation and removes all generated variants together", async () => {
	const product = {
		options: [{ id: "size", label: "Size", values: [{ id: "s", label: "Small" }] }],
		variants: [{ id: "shirt", selectedOptions: { size: "s" }, sku: "S" }]
	};
	const { field, inputs } = await editor("OptionsField", product);
	const structure = await componentOptions("SynchronizedStructure");
	let dialog;
	structure.methods.removeAll.call({
		deleteAllText: "Delete all options and their generated variants?",
		$panel: { dialog: { open: config => { dialog = config; }, close() {} } },
		$emit: (_, rows) => field.updateOptions(rows)
	});

	assert.deepEqual(inputs, []);
	dialog.on.submit();
	assert.deepEqual(inputs, [{ options: [], variants: [] }]);
	assert.equal(product.variants[0].sku, "S");
});

test("switching languages keeps technical edits locked until the default language returns", async () => {
	const { computed } = await componentOptions("ShippingZonesField");
	const field = {
		$panel: { languages: ["en", "pt"], language: { isDefault: true } },
		serverTechnicalLocked: false,
		get panelTechnicalLocked() { return computed.panelTechnicalLocked.call(this); }
	};
	for (const [isDefault, serverLocked, transitioning, locked] of [
		[true, false, false, false],
		[false, false, true, true],
		[false, true, false, true],
		[true, true, true, true],
		[true, false, false, false]
	]) {
		field.$panel.language.isDefault = isDefault;
		field.serverTechnicalLocked = serverLocked;
		assert.equal(computed.languageTransitioning.call(field), transitioning);
		assert.equal(computed.technicalLocked.call(field), locked);
	}
});
