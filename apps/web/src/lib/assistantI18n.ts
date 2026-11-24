/**
 * P22 — SADMS Help Assistant interface text in English / Hindi / Marathi. The topic buttons themselves come from the
 * server in the chosen language (one reviewed source: Phrases.php / sadms_guide.json).
 */
export type AssistantLang = 'en' | 'hi' | 'mr';

export const LANG_LABELS: Record<AssistantLang, string> = { en: 'English', hi: 'हिन्दी', mr: 'मराठी' };

type Strings = {
  title: string;
  entry: string;
  close: string;
  back: string;
  mainMenu: string;
  startAgain: string;
  recent: string;
  placeholder: string;
  send: string;
  checking: string;
  retry: string;
  liveBadge: string;
  staticBadge: string;
  off: string;
  context: string;
  noContext: string;
  checked: string;
  topic: string;
  noRecent: string;
  failed: string;
  tooLong: (max: number) => string;
  language: string;
  intro: string;
  /** Button that opens an app screen; the screen name stays exactly as the app shows it (English). */
  openScreen: (screen: string) => string;
};

export const T: Record<AssistantLang, Strings> = {
  en: {
    title: 'SADMS Help Assistant',
    entry: 'Help',
    close: 'Close',
    back: 'Back',
    mainMenu: 'Main menu',
    startAgain: 'Start again',
    recent: 'Recent conversations',
    placeholder: 'Type a question, order number or shop name…',
    send: 'Send',
    checking: 'Checking…',
    retry: 'Try again',
    liveBadge: 'Guided help • Live SADMS data',
    staticBadge: 'Guided help',
    off: 'The SADMS Help Assistant is switched off on this server.',
    context: 'About',
    noContext: 'No record selected',
    checked: 'Checked',
    topic: 'Help topic',
    noRecent: 'No earlier conversations.',
    failed: 'Could not get an answer. Nothing was checked.',
    tooLong: (max) => `Keep the question under ${max} characters.`,
    language: 'Language',
    intro: 'Guided help with live SADMS information. It only shows and explains — it cannot change orders, payments or deliveries.',
    openScreen: (x) => `Open ${x}`,
  },
  hi: {
    title: 'SADMS Help Assistant',
    entry: 'मदद',
    close: 'बंद करें',
    back: 'वापस',
    mainMenu: 'मुख्य मेनू',
    startAgain: 'फिर से शुरू करें',
    recent: 'पिछली बातचीत',
    placeholder: 'सवाल, ऑर्डर नंबर या दुकान का नाम लिखें…',
    send: 'भेजें',
    checking: 'जाँच हो रही है…',
    retry: 'फिर कोशिश करें',
    liveBadge: 'गाइडेड मदद • लाइव SADMS डेटा',
    staticBadge: 'गाइडेड मदद',
    off: 'इस सर्वर पर SADMS Help Assistant बंद है।',
    context: 'विषय',
    noContext: 'कोई रिकॉर्ड चुना नहीं',
    checked: 'जाँचा',
    topic: 'मदद विषय',
    noRecent: 'कोई पिछली बातचीत नहीं।',
    failed: 'जवाब नहीं मिल सका। कुछ भी जाँचा नहीं गया।',
    tooLong: (max) => `सवाल ${max} अक्षरों से छोटा रखें।`,
    language: 'भाषा',
    intro: 'लाइव SADMS जानकारी के साथ गाइडेड मदद। यह सिर्फ दिखाता और समझाता है — ऑर्डर, भुगतान या डिलीवरी नहीं बदल सकता।',
    openScreen: (x) => `${x} खोलें`,
  },
  mr: {
    title: 'SADMS Help Assistant',
    entry: 'मदत',
    close: 'बंद करा',
    back: 'मागे',
    mainMenu: 'मुख्य मेनू',
    startAgain: 'पुन्हा सुरू करा',
    recent: 'मागील संवाद',
    placeholder: 'प्रश्न, ऑर्डर नंबर किंवा दुकानाचे नाव लिहा…',
    send: 'पाठवा',
    checking: 'तपासत आहे…',
    retry: 'पुन्हा प्रयत्न करा',
    liveBadge: 'मार्गदर्शित मदत • लाइव्ह SADMS डेटा',
    staticBadge: 'मार्गदर्शित मदत',
    off: 'या सर्व्हरवर SADMS Help Assistant बंद आहे.',
    context: 'विषय',
    noContext: 'कोणताही रेकॉर्ड निवडलेला नाही',
    checked: 'तपासले',
    topic: 'मदत विषय',
    noRecent: 'मागील संवाद नाहीत.',
    failed: 'उत्तर मिळाले नाही. काहीही तपासले नाही.',
    tooLong: (max) => `प्रश्न ${max} अक्षरांपेक्षा लहान ठेवा.`,
    language: 'भाषा',
    intro: 'लाइव्ह SADMS माहितीसह मार्गदर्शित मदत. हे फक्त दाखवते आणि समजावते — ऑर्डर, पेमेंट किंवा डिलिव्हरी बदलू शकत नाही.',
    openScreen: (x) => `${x} उघडा`,
  },
};

/** Screen name for the context chip before the server confirms a record. */
export function routeLabel(path: string, lang: AssistantLang): string | null {
  const L: Record<string, Record<AssistantLang, string>> = {
    order: { en: 'This order', hi: 'यह ऑर्डर', mr: 'ही ऑर्डर' },
    trip: { en: 'This trip', hi: 'यह ट्रिप', mr: 'ही ट्रिप' },
  };
  if (/^\/orders\/[0-9a-f-]{36}$/.test(path)) return L.order[lang];
  if (/^\/my-deliveries\/[0-9a-f-]{36}$/.test(path)) return L.trip[lang];
  return null;
}

/** "2026-10-07 04:17:25" (UTC) → "07 Oct, 9:47 am" India time. */
export function istTime(utc: string): string {
  const d = new Date(utc.replace(' ', 'T') + 'Z');
  if (Number.isNaN(d.getTime())) return utc;
  return d.toLocaleString('en-IN', { timeZone: 'Asia/Kolkata', day: '2-digit', month: 'short', hour: 'numeric', minute: '2-digit' });
}
