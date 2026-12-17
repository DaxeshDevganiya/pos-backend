# Cafe POS — Colour palettes

12 palettes. Every palette uses the same token names, so switching is a one-file change in the app theme.

## How the tokens are used

| Token | Used for |
|---|---|
| `primary` | Pay button, selected tile border, active tab, switches |
| `onPrimary` | Text/icons on `primary` |
| `deep` | Total bar (ticket), hero cards (profit, spent today) |
| `accent` | "Review order" button, highlights, badges, peak bar |
| `onAccent` | Text on `accent` |
| `bg` | Screen background |
| `surface` | Cards, tiles, lists, bottom bar |
| `ink` | Main text, prices |
| `muted` | Secondary text, labels |
| `line` | Borders, dividers |
| `chip` / `onChip` | Unselected category chips, soft pills |
| `success` / `warning` / `danger` | Paid / not synced, trial / cancelled, short cash |

Contrast rule: `ink` on `bg` and `surface` must stay ≥ 7:1; `onPrimary` on `primary` ≥ 4.5:1. Prices always use `ink`, never `primary` or `accent`.

---

## Modern palettes

### 1. Midnight neon (dark)
Glowing violet and aqua on deep night blue. Premium; easy on eyes at night.

| Token | Hex |
|---|---|
| primary | `#8B7CFF` |
| onPrimary | `#0E0B1F` |
| deep | `#251E4A` |
| accent | `#3DF5C4` |
| onAccent | `#00251B` |
| bg | `#0E0B1F` |
| surface | `#1A1533` |
| ink | `#F1EEFF` |
| muted | `#A39CC7` |
| line | `#2C2550` |
| chip / onChip | `#2A2350` / `#C9C1FF` |
| success | `#3DF5C4` |
| warning | `#FFC857` |
| danger | `#FF6B81` |

Note: in sunlight on a low-cost phone, dark screens are harder to read. Ship a light partner (Ultraviolet below) and let the user switch.

### 2. Ultraviolet
Electric violet with lime. Fintech feel. Light partner for Midnight neon.

| Token | Hex |
|---|---|
| primary | `#6C3BFF` |
| onPrimary | `#FFFFFF` |
| deep | `#1E1147` |
| accent | `#C8F53B` |
| onAccent | `#1E2600` |
| bg | `#F3F0FF` |
| surface | `#FFFFFF` |
| ink | `#120B2E` |
| muted | `#5F5880` |
| line | `#E2DCF7` |
| chip / onChip | `#E4DCFF` / `#3A1E99` |
| success | `#16A34A` |
| warning | `#D97706` |
| danger | `#DC2626` |

### 3. Electric blue
Sharp blue with sunflower. Clean, confident, trustworthy for payments.

| Token | Hex |
|---|---|
| primary | `#2F5BFF` |
| onPrimary | `#FFFFFF` |
| deep | `#0E1A4D` |
| accent | `#FFC83D` |
| onAccent | `#2B1F00` |
| bg | `#EEF2FF` |
| surface | `#FFFFFF` |
| ink | `#0B1230` |
| muted | `#56608A` |
| line | `#DAE1F7` |
| chip / onChip | `#DCE4FF` / `#1A3399` |
| success | `#16A34A` |
| warning | `#D97706` |
| danger | `#DC2626` |

### 4. Fuchsia pop
Hot pink with mint. Young, loud, very memorable.

| Token | Hex |
|---|---|
| primary | `#E0246F` |
| onPrimary | `#FFFFFF` |
| deep | `#3A0B22` |
| accent | `#3DDBB0` |
| onAccent | `#00261B` |
| bg | `#FFF0F6` |
| surface | `#FFFFFF` |
| ink | `#2A0716` |
| muted | `#7D5466` |
| line | `#F5D9E5` |
| chip / onChip | `#FFD6E6` / `#8F0F42` |
| success | `#15936B` |
| warning | `#C76A00` |
| danger | `#C81E1E` |

### 5. Mango sorbet
Juicy orange on deep navy, with sky blue. Energetic.

| Token | Hex |
|---|---|
| primary | `#F26A0E` |
| onPrimary | `#FFFFFF` |
| deep | `#13203D` |
| accent | `#4CC9F0` |
| onAccent | `#002533` |
| bg | `#FFF4EC` |
| surface | `#FFFFFF` |
| ink | `#13203D` |
| muted | `#626B80` |
| line | `#F3E2D5` |
| chip / onChip | `#FFE2CC` / `#8A3600` |
| success | `#16A34A` |
| warning | `#B45309` |
| danger | `#DC2626` |

Note: `primary` orange with white text is about 3.2:1. Use bold 16 px+ text on the Pay button, or darken primary to `#D65A06`.

### 6. Mint and grape
Fresh mint with violet accent. Calm but modern.

| Token | Hex |
|---|---|
| primary | `#0B9A6D` |
| onPrimary | `#FFFFFF` |
| deep | `#0F2E23` |
| accent | `#A78BFA` |
| onAccent | `#1E0B4D` |
| bg | `#EEFBF6` |
| surface | `#FFFFFF` |
| ink | `#0D231B` |
| muted | `#557367` |
| line | `#D3EDE2` |
| chip / onChip | `#CFF3E4` / `#06573D` |
| success | `#0B9A6D` |
| warning | `#D97706` |
| danger | `#DC2626` |

---

## Classic palettes

### 7. Cardamom (used in prototype v1)
Calm green with turmeric.

| Token | Hex |
|---|---|
| primary | `#1F5C4A` |
| onPrimary | `#FFFFFF` |
| deep | `#123B30` |
| accent | `#E8A317` |
| onAccent | `#2B1D00` |
| bg | `#EEF2EF` |
| surface | `#FFFFFF` |
| ink | `#16201C` |
| muted | `#5E6B66` |
| line | `#DCE3DF` |
| chip / onChip | `#E3EFE9` / `#123B30` |
| success | `#2E8B57` |
| warning | `#8A5A00` |
| danger | `#C2362B` |

### 8. Masala chai
Tea brown with saffron.

| Token | Hex |
|---|---|
| primary | `#6B4430` |
| onPrimary | `#FFFFFF` |
| deep | `#3E2619` |
| accent | `#E07A1F` |
| onAccent | `#FFFFFF` |
| bg | `#F3EFEA` |
| surface | `#FFFFFF` |
| ink | `#2A1B12` |
| muted | `#76655A` |
| line | `#E6DDD4` |
| chip / onChip | `#EFE2D6` / `#5A3624` |
| success | `#2E7D32` |
| warning | `#B45309` |
| danger | `#C0392B` |

### 9. Indigo and saffron
Bold indigo with saffron orange.

| Token | Hex |
|---|---|
| primary | `#2E3A8C` |
| onPrimary | `#FFFFFF` |
| deep | `#1D2560` |
| accent | `#FF8A1F` |
| onAccent | `#2B1300` |
| bg | `#EEF0F7` |
| surface | `#FFFFFF` |
| ink | `#141936` |
| muted | `#5B6283` |
| line | `#DCE0EE` |
| chip / onChip | `#DFE3F5` / `#1D2560` |
| success | `#16A34A` |
| warning | `#C2410C` |
| danger | `#DC2626` |

### 10. Peacock
Teal blue with marigold.

| Token | Hex |
|---|---|
| primary | `#0E6E7A` |
| onPrimary | `#FFFFFF` |
| deep | `#0A4A52` |
| accent | `#F2B705` |
| onAccent | `#2B2000` |
| bg | `#ECF3F4` |
| surface | `#FFFFFF` |
| ink | `#0F2427` |
| muted | `#54696C` |
| line | `#D6E4E6` |
| chip / onChip | `#D5EBEE` / `#0A4A52` |
| success | `#15803D` |
| warning | `#B45309` |
| danger | `#DC2626` |

### 11. Kulfi
Plum with pista green.

| Token | Hex |
|---|---|
| primary | `#6B2D5C` |
| onPrimary | `#FFFFFF` |
| deep | `#45193B` |
| accent | `#9DBB3E` |
| onAccent | `#1E2A00` |
| bg | `#F4EEF2` |
| surface | `#FFFFFF` |
| ink | `#2A1226` |
| muted | `#755D70` |
| line | `#E8DCE4` |
| chip / onChip | `#EDDDE8` / `#45193B` |
| success | `#4D7C0F` |
| warning | `#B45309` |
| danger | `#C81E1E` |

### 12. Night counter (dark)
Green and amber dark mode.

| Token | Hex |
|---|---|
| primary | `#3DD68C` |
| onPrimary | `#06150D` |
| deep | `#0B2A1C` |
| accent | `#F5B83D` |
| onAccent | `#2B1D00` |
| bg | `#121815` |
| surface | `#1C2420` |
| ink | `#E8EFEB` |
| muted | `#93A39B` |
| line | `#2A3530` |
| chip / onChip | `#25302B` / `#B8E8CF` |
| success | `#3DD68C` |
| warning | `#F5B83D` |
| danger | `#FF6B6B` |

---

## Suggested pairs (light + dark)

| Light | Dark |
|---|---|
| Ultraviolet | Midnight neon |
| Cardamom / Mint and grape | Night counter |
| Electric blue | Midnight neon (swap primary to `#6E8BFF`) |

---

## Flutter: one theme class, swap palettes

```dart
class AppPalette {
  final Color primary, onPrimary, deep, accent, onAccent, bg, surface,
      ink, muted, line, chip, onChip, success, warning, danger;
  final Brightness brightness;
  const AppPalette({required this.primary, required this.onPrimary,
    required this.deep, required this.accent, required this.onAccent,
    required this.bg, required this.surface, required this.ink,
    required this.muted, required this.line, required this.chip,
    required this.onChip, required this.success, required this.warning,
    required this.danger, required this.brightness});

  static const midnightNeon = AppPalette(
    brightness: Brightness.dark,
    primary: Color(0xFF8B7CFF), onPrimary: Color(0xFF0E0B1F),
    deep: Color(0xFF251E4A), accent: Color(0xFF3DF5C4), onAccent: Color(0xFF00251B),
    bg: Color(0xFF0E0B1F), surface: Color(0xFF1A1533), ink: Color(0xFFF1EEFF),
    muted: Color(0xFFA39CC7), line: Color(0xFF2C2550),
    chip: Color(0xFF2A2350), onChip: Color(0xFFC9C1FF),
    success: Color(0xFF3DF5C4), warning: Color(0xFFFFC857), danger: Color(0xFFFF6B81));
  // add others the same way

  ThemeData toTheme() => ThemeData(
    useMaterial3: true,
    brightness: brightness,
    scaffoldBackgroundColor: bg,
    colorScheme: ColorScheme(
      brightness: brightness,
      primary: primary, onPrimary: onPrimary,
      secondary: accent, onSecondary: onAccent,
      error: danger, onError: Colors.white,
      surface: surface, onSurface: ink,
      outline: line,
    ),
    dividerColor: line,
  );
}
```

## CSS variables (web panels / prototype)

```css
:root{ /* Midnight neon */
  --primary:#8B7CFF; --on-primary:#0E0B1F; --deep:#251E4A;
  --accent:#3DF5C4; --on-accent:#00251B;
  --bg:#0E0B1F; --surface:#1A1533; --ink:#F1EEFF; --muted:#A39CC7; --line:#2C2550;
  --chip:#2A2350; --on-chip:#C9C1FF;
  --success:#3DF5C4; --warning:#FFC857; --danger:#FF6B81;
}
```

Store the chosen palette key in `tenant_settings` (`theme`) so each cafe can pick its own later.
