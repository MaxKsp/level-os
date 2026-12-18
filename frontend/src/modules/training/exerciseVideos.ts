const EXERCISE_VIDEO_SEARCHES: Record<string, string> = {
  "supino reto": "como fazer supino reto corretamente",
  "supino inclinado": "como fazer supino inclinado corretamente",
  "agachamento livre": "como fazer agachamento livre corretamente",
  agachamento: "como fazer agachamento corretamente",
  "levantamento terra": "como fazer levantamento terra corretamente",
  "leg press": "como usar leg press corretamente",
  "puxada frontal": "como fazer puxada frontal corretamente",
  "remada baixa": "como fazer remada baixa corretamente",
  "remada curvada": "como fazer remada curvada corretamente",
  desenvolvimento: "como fazer desenvolvimento de ombro corretamente",
  "elevacao lateral": "como fazer elevacao lateral corretamente",
  "rosca direta": "como fazer rosca direta corretamente",
  "rosca alternada": "como fazer rosca alternada corretamente",
  "triceps testa": "como fazer triceps testa corretamente",
  "triceps corda": "como fazer triceps corda corretamente",
  "cadeira extensora": "como usar cadeira extensora corretamente",
  "cadeira flexora": "como usar cadeira flexora corretamente",
  stiff: "como fazer stiff corretamente",
  afundo: "como fazer afundo corretamente",
  panturrilha: "como fazer panturrilha em pe corretamente",
  abdominal: "como fazer abdominal corretamente",
  prancha: "como fazer prancha isometrica corretamente",
  flexao: "como fazer flexao de braco corretamente",
  "barra fixa": "como fazer barra fixa corretamente",
  polichinelo: "como fazer polichinelo corretamente",
  burpee: "como fazer burpee corretamente",
  "mountain climber": "como fazer mountain climber corretamente",
  corrida: "tecnica de corrida para iniciantes",
  "corda naval": "como usar corda naval corretamente",
  "kettlebell swing": "como fazer kettlebell swing corretamente",
}

function normalize(value: string): string {
  return value.normalize("NFD").replace(/[\u0300-\u036f]/g, "").toLocaleLowerCase("pt-BR").trim()
}

export function findExerciseVideo(exerciseName: string): string | undefined {
  const query = EXERCISE_VIDEO_SEARCHES[normalize(exerciseName)]
  return query ? `https://www.youtube.com/results?search_query=${query.replaceAll(" ", "+")}` : undefined
}
