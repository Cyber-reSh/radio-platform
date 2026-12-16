/*
 * Node ab Version 25 bringt ein eigenes `localStorage` mit, das ohne --localstorage-file `undefined` liefert und das
 * von jsdom verdeckt. Die Tests bekommen deshalb einen Speicher im Arbeitsspeicher, der sich wie der des Browsers verhält.
 */
if (typeof globalThis.localStorage === 'undefined') {
  const data = new Map<string, string>()
  const storage: Storage = {
    get length() { return data.size },
    clear: () => data.clear(),
    getItem: (key) => data.get(key) ?? null,
    key: (index) => [...data.keys()][index] ?? null,
    removeItem: (key) => { data.delete(key) },
    setItem: (key, value) => { data.set(key, String(value)) },
  }
  Object.defineProperty(globalThis, 'localStorage', { value: storage, configurable: true })
}
