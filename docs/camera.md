Freut mich dass es funktioniert! 🎉 Hier die Erklärung:

---

### `BG_LEARN_DURATION` (aktuell: 3000ms)

Das ist die **Dauer des Kalibrierungsvorgangs** nach jedem Reset.

```javascript
const BG_LEARN_DURATION = 3000; // 3 Sekunden
```


Alle 100ms wird ein neuer Frame eingesammelt — bei 3000ms sind das **30 Frames** die gemittelt werden.

| Wert | Effekt |
|------|--------|
| `1500` | Schnellere Kalibrierung, aber anfälliger für Ausreißer (z.B. kurze Lichtveränderung) |
| `3000` | Guter Mittelwert ✅ |
| `5000` | Sehr stabiler Hintergrund, aber der Nutzer wartet länger auf "KARTE IN DEN RAHMEN LEGEN..." |

**Wann erhöhen?** Wenn der Scanner in einer Umgebung mit wechselndem Licht (z.B. Neonflackern, Sonnenlicht) betrieben wird.

**Wann senken?** Wenn die Kalibrierungspause nervig ist und die Lichtverhältnisse stabil sind.

---

### `BG_LEARN_ALPHA` (aktuell: 0.1)

Das ist das **Gewicht jedes neuen Frames** beim gleitenden Durchschnitt.

```
neuer Hintergrund = alter Hintergrund × (1 - alpha) + neuer Frame × alpha
                  = alter Hintergrund × 0.9          + neuer Frame × 0.1
```


Stell es dir wie **Farben mischen** vor:

| Wert | Effekt |
|------|--------|
| `0.01` | Jeder neue Frame hat sehr wenig Einfluss → extrem träger, stabiler Hintergrund |
| `0.1` | Ausgewogen — nach ~20 Frames ist der Hintergrund gut eingeschwungen ✅ |
| `0.5` | Jeder Frame hat 50% Gewicht → Hintergrund reagiert sehr schnell auf Änderungen |
| `1.0` | Kein Durchschnitt mehr — jeder Frame **ersetzt** sofort den Hintergrund |

**Wann senken (z.B. `0.05`)?** Wenn Schattenwurf oder Handbewegung beim Einlegen der Karte fälschlicherweise in den Hintergrund eingespeichert wird.

**Wann erhöhen (z.B. `0.3`)?** Wenn sich die Lichtverhältnisse schnell ändern und der Hintergrund sich anpassen soll.

---

### Zusammenspiel der beiden Werte

Die Anzahl der Frames bis der Hintergrund zu **~63% konvergiert** lässt sich berechnen als:

```
Frames = 1 / alpha = 1 / 0.1 = 10 Frames
Zeit   = 10 × 100ms = 1 Sekunde
```


Mit `BG_LEARN_DURATION = 3000ms` haben wir also **3× diese Zeit** als Sicherheitspuffer — der Hintergrund ist nach 3 Sekunden sehr gut eingeschwungen. 👌
