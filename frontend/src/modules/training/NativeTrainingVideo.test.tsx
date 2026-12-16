import { fireEvent, render, screen } from "@testing-library/react"
import { describe, expect, it } from "vitest"
import type { LibraryExercise } from "./exerciseCatalog"
import { NativeTrainingVideo } from "./NativeTrainingVideo"

const base: LibraryExercise = {
  id: "wger-10", name: "Leg press", group: "Pernas", modality: "forca",
  equipment: "Máquina", cue: "Controle a amplitude.", source: "wger",
  sourceUrl: "https://wger.de/exercise/10/view",
  imageUrl: "https://wger.de/media/exercise.png",
  motionFrames: ["https://wger.de/media/exercise.png"],
  steps: ["Ajuste o banco antes de começar.", "Desça com controle e mantenha os pés apoiados."],
}

describe("NativeTrainingVideo", () => {
  it("reproduz vídeo direto licenciado dentro do Level OS", () => {
    const exercise = { ...base, video: {
      url: "https://wger.de/media/exercise-video/10/demo.mp4",
      license: "CC-BY-SA 4", author: "Wger",
    } }
    render(<NativeTrainingVideo exercise={exercise} />)
    const player = screen.getByLabelText("Vídeo de execução de Leg press")
    expect(player.tagName).toBe("VIDEO")
    expect(player).toHaveAttribute("src", exercise.video.url)
    expect(screen.getByText("VÍDEO LEVEL OS")).toBeInTheDocument()
  })

  it("incorpora vídeo explicativo do YouTube junto do passo a passo", () => {
    const exercise: LibraryExercise = { ...base, source: "workout-db", formCues: ["Mantenha o tronco estável."], video: {
      url: "https://www.youtube.com/watch?v=gBZkSn-zsD0",
      provider: "youtube", youtubeId: "gBZkSn-zsD0", startSeconds: 12, author: "Coach",
    } }
    render(<NativeTrainingVideo exercise={exercise} />)
    const player = screen.getByTitle("Vídeo explicativo de Leg press")
    expect(player.tagName).toBe("IFRAME")
    expect(player).toHaveAttribute("src", expect.stringContaining("youtube-nocookie.com/embed/gBZkSn-zsD0"))
    expect(player).toHaveAttribute("src", expect.stringContaining("start=12"))
    expect(screen.getByText("VÍDEO DEMONSTRATIVO")).toBeInTheDocument()
    expect(screen.getByText("Passo a passo · PT-BR")).toBeInTheDocument()
    expect(screen.getByText(/O vídeo pode estar no idioma original/)).toBeInTheDocument()
    expect(screen.getByText("Mantenha o tronco estável.")).toBeInTheDocument()
  })

  it("oferece tutorial guiado quando não existe vídeo direto", () => {
    render(<NativeTrainingVideo exercise={{ ...base, video: null }} />)
    expect(screen.getByText("TUTORIAL GUIADO")).toBeInTheDocument()
    expect(screen.getAllByText("Ajuste o banco antes de começar.").length).toBeGreaterThan(0)
    expect(screen.getByRole("button", { name: "Reproduzir" })).toBeInTheDocument()
    fireEvent.click(screen.getByLabelText("Próxima etapa"))
    expect(screen.getAllByText("Desça com controle e mantenha os pés apoiados.").length).toBeGreaterThan(0)
  })

  it("offers a clearly labeled Portuguese YouTube search for mapped exercises", () => {
    render(<NativeTrainingVideo exercise={{ ...base, video: null }} />)
    expect(screen.getByRole("link", { name: "Buscar tutorial no YouTube" })).toHaveAttribute(
      "href",
      "https://www.youtube.com/results?search_query=como+usar+leg+press+corretamente",
    )
  })

  it("does not offer an external tutorial search for an unmapped exercise", () => {
    render(<NativeTrainingVideo exercise={{ ...base, name: "Exercício sem referência", video: null }} />)
    expect(screen.queryByRole("link", { name: "Buscar tutorial no YouTube" })).not.toBeInTheDocument()
  })
})
