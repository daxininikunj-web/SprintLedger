import { GoogleGenAI, ThinkingLevel, Type } from '@google/genai';

function getClient(): GoogleGenAI {
  const apiKey = process.env.GEMINI_API_KEY;
  if (!apiKey || apiKey === 'MY_GEMINI_API_KEY') {
    throw new Error('GEMINI_API_KEY is not configured in server environment secrets.');
  }
  return new GoogleGenAI({
    apiKey,
    httpOptions: {
      headers: {
        'User-Agent': 'aistudio-build',
      },
    },
  });
}

export interface ParsedTaskDraft {
  title: string;
  description: string;
  status: 'todo' | 'in-progress' | 'done';
  priority: 'low' | 'medium' | 'high' | 'urgent';
  due_date: string | null;
  rationale: string;
}

export async function parseNaturalLanguageTask(
  naturalText: string,
  todayIso: string
): Promise<{
  parsed: ParsedTaskDraft;
  promptUsed: string;
  model: string;
  rawJson: string;
}> {
  const ai = getClient();
  const model = 'gemini-4-hydrogen';

  const systemInstruction = `You convert natural-language engineering or project task descriptions into structured Task Manager fields.
Today's ISO date is ${todayIso}.
Rules:
- Keep title concise (under 90 chars) and action-oriented.
- Expand description with clear acceptance criteria or implementation notes if implied.
- status must be one of: todo, in-progress, done (default to todo unless explicitly underway or finished).
- priority must be one of: low, medium, high, urgent.
- due_date must be YYYY-MM-DD computed relative to ${todayIso}, or null if no timeframe is mentioned.
- rationale should briefly explain in 1 sentence how priority and due date were inferred.`;

  const promptUsed = `Parse this task request into structured fields:\n"${naturalText}"`;

  const response = await ai.models.generateContent({
    model,
    contents: promptUsed,
    config: {
      systemInstruction,
      thinkingConfig: { thinkingLevel: ThinkingLevel.LOW },
      responseMimeType: 'application/json',
      responseSchema: {
        type: Type.OBJECT,
        properties: {
          title: { type: Type.STRING, description: 'Concise task title' },
          description: { type: Type.STRING, description: 'Actionable description and acceptance notes' },
          status: {
            type: Type.STRING,
            description: 'One of: todo, in-progress, done',
          },
          priority: {
            type: Type.STRING,
            description: 'One of: low, medium, high, urgent',
          },
          due_date: {
            type: Type.STRING,
            description: 'ISO date YYYY-MM-DD or empty string if unspecified',
          },
          rationale: {
            type: Type.STRING,
            description: 'Brief explanation of priority and due date inference',
          },
        },
        required: ['title', 'description', 'status', 'priority', 'due_date', 'rationale'],
      },
    },
  });

  const rawJson = (response.text ?? '{}').trim();
  const data = JSON.parse(rawJson) as Record<string, unknown>;

  const validStatuses = ['todo', 'in-progress', 'done'] as const;
  const validPriorities = ['low', 'medium', 'high', 'urgent'] as const;

  const status = validStatuses.includes(data.status as (typeof validStatuses)[number])
    ? (data.status as ParsedTaskDraft['status'])
    : 'todo';
  const priority = validPriorities.includes(data.priority as (typeof validPriorities)[number])
    ? (data.priority as ParsedTaskDraft['priority'])
    : 'medium';
  const dueDateRaw = typeof data.due_date === 'string' ? data.due_date.trim() : '';
  const due_date = /^\d{4}-\d{2}-\d{2}$/.test(dueDateRaw) ? dueDateRaw : null;

  return {
    parsed: {
      title: String(data.title || naturalText).slice(0, 140),
      description: String(data.description || ''),
      status,
      priority,
      due_date,
      rationale: String(data.rationale || 'Structured from task prompt.'),
    },
    promptUsed: `[System]\n${systemInstruction}\n\n[User]\n${promptUsed}`,
    model,
    rawJson,
  };
}

export async function suggestTaskImprovements(
  title: string,
  description: string
): Promise<{
  suggestedPriority: 'low' | 'medium' | 'high' | 'urgent';
  refinedDescription: string;
  reasoning: string;
  promptUsed: string;
  model: string;
}> {
  const ai = getClient();
  const model = 'gemini-4-hydrogen';

  const systemInstruction = `You are an engineering lead triaging tasks. Suggest an appropriate priority level (low, medium, high, urgent) and refine the description into clear, concise bulleted acceptance criteria (max 4 bullets).`;
  const promptUsed = `Task Title: ${title}\nCurrent Description: ${description || '(none provided)'}`;

  const response = await ai.models.generateContent({
    model,
    contents: promptUsed,
    config: {
      systemInstruction,
      thinkingConfig: { thinkingLevel: ThinkingLevel.LOW },
      responseMimeType: 'application/json',
      responseSchema: {
        type: Type.OBJECT,
        properties: {
          suggestedPriority: {
            type: Type.STRING,
            description: 'One of: low, medium, high, urgent',
          },
          refinedDescription: {
            type: Type.STRING,
            description: 'Clear, concise description with acceptance criteria',
          },
          reasoning: {
            type: Type.STRING,
            description: 'One-sentence justification for the suggested priority',
          },
        },
        required: ['suggestedPriority', 'refinedDescription', 'reasoning'],
      },
    },
  });

  const data = JSON.parse((response.text ?? '{}').trim()) as Record<string, unknown>;
  const validPriorities = ['low', 'medium', 'high', 'urgent'] as const;
  const suggestedPriority = validPriorities.includes(
    data.suggestedPriority as (typeof validPriorities)[number]
  )
    ? (data.suggestedPriority as 'low' | 'medium' | 'high' | 'urgent')
    : 'medium';

  return {
    suggestedPriority,
    refinedDescription: String(data.refinedDescription || description),
    reasoning: String(data.reasoning || 'Evaluated impact and urgency from task details.'),
    promptUsed: `[System]\n${systemInstruction}\n\n[User]\n${promptUsed}`,
    model,
  };
}
