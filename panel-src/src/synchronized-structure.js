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
