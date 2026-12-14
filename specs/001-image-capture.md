# Especificación 001: Capa de Captura de Imágenes y Configuración de Dispositivos

- **Estado:** Implementado / Verificado
- **Fase:** 1
- **Módulo:** `ScanOrderIa\Capture`

## 1. Objetivo
Proveer un mecanismo desacoplado para obtener la imagen de entrada del sistema (fotografía de la zona de escaneo), permitiendo alternar entre distintas fuentes (archivos locales en esta PoC o cámaras físicas/IP en el futuro) exclusivamente mediante configuración, manteniendo almacenados los parámetros de todos los dispositivos disponibles.

## 2. Requisitos Funcionales
1. **Configuración centralizada (`config/devices.json`):**
   - Debe permitir definir múltiples perfiles de dispositivos simultáneamente bajo una clave `devices`.
   - Debe existir una clave raíz `active_device` que indique el identificador exacto del único dispositivo activo durante la ejecución.
2. **Exclusividad de ejecución:**
   - El sistema solo instanciará y utilizará el dispositivo señalado en `active_device`. Las configuraciones del resto de dispositivos se conservan intactas en el fichero pero no se inicializan.
3. **Soporte para fuentes basadas en ficheros (`filesystem`):**
   - Debe permitir capturar una imagen específica indicando su ruta o leer la siguiente imagen disponible dentro de un directorio configurado (seleccionando la primera imagen válida ordenada alfabéticamente), filtrando por extensiones válidas (`jpg`, `jpeg`, `png`).
4. **Preparación para cámaras (`camera` / `v4l2` / `http_snapshot`):**
   - La arquitectura debe soportar la incorporación de drivers de cámara sin modificar los consumidores de la imagen. En esta PoC se dejará implementado un adaptador stub/preparado (`CameraImageSource`) que valide la configuración y lance una excepción controlada (`DeviceNotAvailableException`) si no hay hardware conectado.
5. **Inmutabilidad del resultado:**
   - La captura exitosa debe devolver un objeto inmutable (`CapturedImage`) con la ruta absoluta al archivo legible, el nombre del dispositivo origen, el formato MIME y la marca de tiempo de captura.

## 3. Contrato Técnico (Interfaces y DTOs)

### 3.1. Esquema de Configuración (`config/devices.json`)
```json
{
    "active_device": "filesystem",
    "devices": {
        "filesystem": {
            "driver": "filesystem",
            "input_directory": "tests/fixtures/samples",
            "allowed_extensions": ["jpg", "jpeg", "png"]
        },
        "usb_camera": {
            "driver": "v4l2",
            "device_path": "/dev/video0",
            "resolution": "1920x1080",
            "format": "mjpeg"
        },
        "ip_camera": {
            "driver": "http_snapshot",
            "snapshot_url": "http://192.168.1.100/snapshot.jpg",
            "timeout_seconds": 5
        }
    }
}
```

### 3.2. Contratos PHP (namespace `ScanOrderIa\Capture`)

**`CapturedImage`** (DTO `final class` con propiedades `readonly`):
- `public string $path` (ruta absoluta al archivo legible)
- `public string $deviceName` (nombre del dispositivo origen)
- `public string $mimeType` (formato MIME: `image/jpeg` o `image/png`)
- `public \DateTimeImmutable $capturedAt` (marca de tiempo de captura)
- El constructor valida que el archivo exista; lanza `\InvalidArgumentException` si no.

**`ImageSourceInterface`:**
- `public function capture(?string $imagePath = null): CapturedImage;` (Si se proporciona `$imagePath`, valida existencia y extensión; si es un nombre suelto se resuelve contra `inputDirectory`; si se omite, selecciona la primera imagen válida ordenada del directorio configurado.)
- `public function getDeviceName(): string;`

**`BatchImageSourceInterface`** (puerto opcional, extiende `ImageSourceInterface`):
- `public function listImages(): array;` (Devuelve `list<string>` con rutas absolutas ordenadas alfabéticamente y filtradas por las extensiones permitidas.)
- Solo lo implementan las fuentes capaces de enumerar imágenes (en esta PoC, `FilesystemImageSource`); `CameraImageSource` no lo implementa.
- Contrato: directorio inexistente o no legible ⇒ `CaptureException`; directorio sin imágenes válidas ⇒ `[]`.

**`FilesystemImageSource`** (implementación `final class` de `ImageSourceInterface` y `BatchImageSourceInterface`):
- Constructor: `string $deviceName`, `string $inputDirectory`, `array $allowedExtensions = ['jpg', 'jpeg', 'png']`
- `capture(null)`: escanea el directorio, filtra por extensiones, ordena alfabéticamente, devuelve la primera.
- `capture($imagePath)`: valida existencia del archivo y extensión permitida; si recibe un nombre suelto (`sample_001.jpg`), lo resuelve contra `inputDirectory`.
- `listImages()`: escanea el directorio, filtra por extensiones y devuelve todas las rutas ordenadas alfabéticamente.

**`CameraImageSource`** (stub `final class` de `ImageSourceInterface`):
- Constructor: `string $deviceName`, `array $config`
- `capture()`: siempre lanza `DeviceNotAvailableException`.

**`ImageSourceFactory`:**
- `public static function fromConfigFile(string $configPath): ImageSourceInterface;`
- `public static function fromConfigArray(array $config): ImageSourceInterface;`
- Lee `active_device`, localiza su configuración en `devices`, instancia `FilesystemImageSource` o `CameraImageSource` según el `driver`.

### 3.3. Excepciones de dominio (namespace `ScanOrderIa\Capture\Exception`)
- `CaptureException` (clase base, extiende `\RuntimeException`)
- `ConfigurationException` (`final`, extiende `CaptureException`): JSON inválido, archivo de config inexistente, `active_device` no encontrado.
- `DeviceNotAvailableException` (`final`, extiende `CaptureException`): hardware no conectado (cámaras).

## 4. Criterios de Aceptación (Tests obligatorios)
1. **Inmutabilidad de `CapturedImage`:** Dado un archivo temporal válido, el constructor almacena correctamente `path`, `deviceName`, `mimeType` y `capturedAt`. Dado un archivo inexistente, lanza `\InvalidArgumentException`.
2. **Captura por directorio:** Dado un directorio con `a_sample.png`, `b_sample.jpg` e `ignore.txt`, `capture()` devuelve `a_sample.png` (primera ordenada, `.txt` excluida).
3. **Captura por ruta específica:** Dado un archivo `target.jpg` existente, `capture($path)` devuelve un `CapturedImage` con esa ruta y MIME `image/jpeg`.
4. **Rechazo de extensión no permitida:** Dado un archivo `target.txt`, `capture($path)` lanza `CaptureException`.
5. **Directorio vacío:** `capture()` sin imágenes válidas lanza `CaptureException`.
6. **Directorio inexistente:** `capture()` sobre ruta inexistente lanza `CaptureException`.
7. **Stub de cámara:** `CameraImageSource::capture()` siempre lanza `DeviceNotAvailableException`.
8. **Factory desde config array:** Según el `driver` y `active_device`, instancia `FilesystemImageSource` o `CameraImageSource`.
9. **Factory desde archivo:** `fromConfigFile('config/devices.json')` devuelve `FilesystemImageSource` con `deviceName === 'filesystem'`.
10. **Factory con config inválida:** `active_device` ausente o dispositivo no encontrado lanzan `ConfigurationException`.
11. **Suite de regresión sobre muestras reales (`tests/fixtures/samples/`):** Capturar las 6 imágenes de muestra (`sample_001.jpg` … `sample_006.jpg`) individualmente mediante `capture($path)` y verificar que cada `CapturedImage` tiene ruta absoluta válida, MIME `image/jpeg` y `deviceName` correcto. *Nota: las muestras `sample_001`–`sample_003` son las originales; el cliente añadió `sample_004`–`sample_006` durante la Fase 3, por lo que la suite pasa de 3 a 6 imágenes.*
12. **Listado en lote (`BatchImageSourceInterface`):** `FilesystemImageSource::listImages()` devuelve todas las imágenes válidas del directorio en orden alfabético, excluye extensiones no permitidas, devuelve `[]` si no hay imágenes válidas y lanza `CaptureException` si el directorio no existe.
13. **Nombre suelto:** `capture('sample_001.jpg')` resuelve el archivo contra `inputDirectory` y devuelve una ruta absoluta válida. `inputDirectory` tiene prioridad sobre un archivo homónimo en el directorio de trabajo.
