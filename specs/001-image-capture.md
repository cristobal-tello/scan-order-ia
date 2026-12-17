# Especificación 001: Capa de Captura de Imágenes y Configuración de Dispositivos

- **Estado:** Implementado / Verificado (suite simplificada)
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
   - Debe permitir capturar una imagen específica indicando su ruta o nombre, capturar la primera imagen disponible del directorio o enumerar todas las imágenes válidas del directorio configurado, ordenadas alfabéticamente y filtradas por extensiones válidas (`jpg`, `jpeg`, `png`).
4. **Preparación para cámaras (`camera` / `v4l2` / `http_snapshot`):**
   - La arquitectura debe soportar la incorporación de drivers de cámara sin modificar los consumidores de la imagen. En esta PoC se deja un adaptador stub (`CameraImageSource`) que valide la configuración, no enumera imágenes (`listImages()` devuelve `[]`) y lanza una excepción controlada (`DeviceNotAvailableException`) al capturar si no hay hardware conectado.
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
- El constructor valida que la ruta sea absoluta (`str_starts_with($this->path, '/')`), que el archivo exista y que sea legible (`is_readable`); lanza `\InvalidArgumentException` si la ruta no es absoluta, no existe o no es legible.

**`ImageSourceInterface`:**
- `public function capture(?string $imagePath = null): CapturedImage;` (Si se proporciona `$imagePath`, valida existencia y extensión; si es un nombre suelto se resuelve contra `inputDirectory`; si se omite, selecciona la primera imagen válida ordenada del directorio configurado.)
- `public function listImages(): array;` (`list<string>` con rutas absolutas ordenadas alfabéticamente y filtradas por las extensiones permitidas.)
- `public function getDeviceName(): string;`

Contrato de `listImages()`:
- En `FilesystemImageSource`: directorio inexistente o no legible => `CaptureException`; directorio sin imágenes válidas => `[]`.
- En `CameraImageSource`: devuelve `[]` (una cámara no enumera un directorio; el CLI procesa una captura única cuando la lista está vacía).

**`FilesystemImageSource`** (implementación `final class` de `ImageSourceInterface`):
- Constructor: `string $deviceName`, `string $inputDirectory`, `array $allowedExtensions = ['jpg', 'jpeg', 'png']`, `?ClockInterface $clock = null`
- `capture(null)`: usa `listImages()` y devuelve la primera imagen; lanza `CaptureException` si no hay imágenes válidas.
- `capture($imagePath)`: valida existencia del archivo y extensión permitida; si recibe un nombre suelto (`sample_001.jpg`), lo resuelve contra `inputDirectory` con prioridad sobre el directorio de trabajo.
- `listImages()`: escanea el directorio, filtra por extensiones y devuelve todas las rutas ordenadas alfabéticamente.

**`CameraImageSource`** (stub `final class` de `ImageSourceInterface`):
- Constructor: `string $deviceName`, `array $config`. Valida que `$config` contenga una clave `driver` con valor de tipo string no vacío; lanza `ConfigurationException` en caso contrario.
- `listImages()`: devuelve `[]`.
- `capture()`: siempre lanza `DeviceNotAvailableException`.

**`ImageSourceFactory`:**
- `public static function fromConfigFile(string $configPath, ?string $baseDirectory = null, ?ClockInterface $clock = null): ImageSourceInterface;`
- `public static function fromConfigArray(array $config, ?string $baseDirectory = null, ?ClockInterface $clock = null): ImageSourceInterface;`
- Lee `active_device`, localiza su configuración en `devices`, valida el `driver` contra una whitelist de drivers soportados (`filesystem`, `v4l2`, `http_snapshot`) y lanza `ConfigurationException` si el driver no está soportado, instancia `FilesystemImageSource` o `CameraImageSource` según el `driver`. Para el driver `filesystem`, `input_directory` es **obligatorio** (lanza `ConfigurationException` si falta o está vacío) y se resuelve como relativo contra `$baseDirectory` cuando se proporciona.

### 3.3. Excepciones de dominio (namespace `ScanOrderIa\Capture\Exception`)
- `CaptureException` (clase base, extiende `\RuntimeException`)
- `ConfigurationException` (`final`, extiende `CaptureException`): JSON inválido, archivo de config inexistente, `active_device` no encontrado.
- `DeviceNotAvailableException` (`final`, extiende `CaptureException`): hardware no conectado (cámaras).

## 4. Criterios de Aceptación
1. **Inmutabilidad de `CapturedImage`:** Dado un archivo temporal válido, el constructor almacena correctamente `path`, `deviceName`, `mimeType` y `capturedAt`. Dado un archivo inexistente, lanza `\InvalidArgumentException`.
2. **Captura por directorio:** Dado un directorio con `a_sample.png`, `b_sample.jpg` e `ignore.txt`, `capture()` devuelve `a_sample.png` (primera ordenada, `.txt` excluida).
3. **Captura por ruta específica:** Dado un archivo `target.jpg` existente, `capture($path)` devuelve un `CapturedImage` con esa ruta y MIME `image/jpeg`.
4. **Rechazo de extensión no permitida:** Dado un archivo `target.txt`, `capture($path)` lanza `CaptureException`.
5. **Directorio vacío:** `capture()` sin imágenes válidas lanza `CaptureException`.
6. **Directorio inexistente:** `capture()` sobre ruta inexistente lanza `CaptureException`.
7. **Listado de imágenes:** `FilesystemImageSource::listImages()` devuelve todas las imágenes válidas del directorio en orden alfabético, excluye extensiones no permitidas, devuelve `[]` si no hay imágenes válidas y lanza `CaptureException` si el directorio no existe.
8. **Stub de cámara:** `CameraImageSource::capture()` siempre lanza `DeviceNotAvailableException` y `listImages()` devuelve `[]`.
9. **Factory desde config array:** Según el `driver` y `active_device`, instancia `FilesystemImageSource` o `CameraImageSource`.
10. **Factory desde archivo:** `fromConfigFile('config/devices.json')` devuelve `FilesystemImageSource` con `deviceName === 'filesystem'`.
11. **Factory con config inválida:** `active_device` ausente o dispositivo no encontrado lanzan `ConfigurationException`.
12. **Suite de regresión sobre muestras reales (`tests/fixtures/samples/`):** las 9 imágenes de muestra (`sample_001.jpg` ... `sample_009.jpg`) se resuelven por nombre suelto contra el `input_directory` configurado y devuelven un `CapturedImage` con ruta absoluta válida.
13. **Nombre suelto:** `capture('sample_001.jpg')` resuelve el archivo contra `inputDirectory` y devuelve una ruta absoluta válida. `inputDirectory` tiene prioridad sobre un archivo homónimo en el directorio de trabajo.
