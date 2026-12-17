import type { Track } from './types'

/** A song's artists one by one; older copies of the catalog only have the joined line. */
export function artistsOf(track: Pick<Track, 'artist'> & { artists?: string[] | null }): string[] {
  if (track.artists?.length) return track.artists
  return track.artist ? [track.artist] : []
}
