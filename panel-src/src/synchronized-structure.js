// Kirby switches the Panel language before the new field props arrive.
// Lock technical edits immediately and hide the previous language until both agree.
export const structureLanguage = {
	panelTechnicalLocked() {
		return this.$panel.languages.length > 1 && this.$panel.language.isDefault === false;
	},
	technicalLocked() {
		return this.serverTechnicalLocked || this.panelTechnicalLocked;
	},
	languageTransitioning() {
		return this.$panel.languages.length > 1 && this.serverTechnicalLocked !== this.panelTechnicalLocked;
	}
};

export function drawerFields(editor, fields, column) {
	const subfields = editor.$helper.field.subfields(editor, fields);

	if (column) {
		subfields[column].autofocus = true;
	}

	return subfields;
}

// Kirby's Structure drawer couples navigation to deletion. Form drawer options let fixed rows keep just the arrows.
export function drawerOptions({ index, count, translate, navigate, remove }) {
	// A new draft has no position in the list yet.
	const options = [
		{
			icon: "angle-left",
			title: translate("prev"),
			disabled: index <= 0,
			click: () => navigate(-1)
		},
		{
			icon: "angle-right",
			title: translate("next"),
			disabled: index < 0 || index >= count - 1,
			click: () => navigate(1)
		}
	];

	if (index >= 0 && remove) {
		options.push({ icon: "trash", title: translate("delete"), click: remove });
	}

	return options;
}

export function translatedRows(rows, submittedRows) {
	// A cleared label restores inheritance. Missing rows keep their existing translation.
	const labels = new Map(submittedRows.map(row => [row._id, row.label ?? ""]));

	return rows.map(row => ({
		...row,
		label: labels.get(row.id) ?? row.label
	}));
}

export function stableId() {
	const alphabet = "abcdefghijklmnopqrstuvwxyz0123456789";
	let id = "";

	while (id.length < 16) {
		const bytes = new Uint8Array(16);
		globalThis.crypto.getRandomValues(bytes);

		for (const byte of bytes) {
			// 252 is the largest multiple of 36 below 256, avoiding modulo bias.
			if (byte < 252) {
				id += alphabet[byte % alphabet.length];
			}

			if (id.length === 16) {
				break;
			}
		}
	}

	return id;
}

export function resolveStableId(temporaryId, ids, createId = stableId) {
	if (typeof temporaryId === "string" && temporaryId !== "") {
		if (ids.has(temporaryId) === false) {
			ids.set(temporaryId, createId());
		}

		return ids.get(temporaryId);
	}

	return createId();
}
