import { describe, expect, it } from "vitest"
import { findExerciseVideo } from "./exerciseVideos"

describe("findExerciseVideo", () => {
  it("finds an exercise-specific tutorial search regardless of accents and case", () => {
    expect(findExerciseVideo("ELEVAÇÃO LATERAL")).toBe(
      "https://www.youtube.com/results?search_query=como+fazer+elevacao+lateral+corretamente",
    )
  })

  it("does not suggest a tutorial when the exercise name is ambiguous or unknown", () => {
    expect(findExerciseVideo("supino")).toBeUndefined()
    expect(findExerciseVideo("exercício sem referência")).toBeUndefined()
  })
})
