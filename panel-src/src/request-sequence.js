// Tracks which response may update component state while earlier HTTP requests finish normally.
// Calls without a key share one sequence. Keyed calls only supersede requests for the same key.
export function createRequestSequence() {
	const requests = new Map();

	return {
		start(key) {
			const request = Symbol();
			requests.set(key, request);

			return () => requests.get(key) === request;
		},
		invalidate(key) {
			requests.delete(key);
		}
	};
}
