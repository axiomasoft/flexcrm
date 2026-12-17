// Демонстрация публичной операции Yjs, которую F1.8 инкапсулирует в Hub.
export function createProjectionContext(doc, yjs) {
  let structs
  return {
    readMapRoot(name, allowedRoots) {
      if (!allowedRoots.includes(name) || [...doc.share.keys()].some(key => !allowedRoots.includes(key))) {
        throw new TypeError('Unknown canvas root')
      }
      structs ??= yjs.decodeUpdateV2(yjs.encodeStateAsUpdateV2(doc)).structs
      if (structs.some(item => item.parent === name && item.parentSub === null)) {
        throw new TypeError('Unexpected sequence data in canvas root')
      }
      return new Map(doc.getMap(name))
    },
  }
}
