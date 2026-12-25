// A reload replaces the native process. Its window can disappear between
// two XTest requests even if a newer window already has the same XID.
export async function frame(find, probe, settle, reloading) {
  const id = find()
  if (!id) return
  try {
    probe('focus', id)
    await settle()
    if (id !== find()) return
    const pixels = probe('shot', id)
    if (id === find()) return { id, pixels }
  } catch (error) {
    const failure = /error_kind: (Window|Drawable), error_code: (\d+), sequence: \d+, bad_value: (\d+),/.exec(
      error.stderr?.toString() ?? ''
    )
    if (!reloading || error.status !== 1 || !failure || failure[3] !== id ||
        failure[2] !== (failure[1] === 'Window' ? '3' : '9')) throw error
    // Only reacquire a frame. Never repeat input to the application.
    console.log('Native window closed during reload; locating its replacement')
  }
}
