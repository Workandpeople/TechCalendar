import { PermissionsAndroid, Platform } from 'react-native';
import { CameraOptions, ImagePickerResponse, launchCamera } from 'react-native-image-picker';

export async function capturePhoto(options: CameraOptions): Promise<ImagePickerResponse> {
  if (Platform.OS === 'android') {
    const permission = await PermissionsAndroid.request(PermissionsAndroid.PERMISSIONS.CAMERA);
    if (permission !== PermissionsAndroid.RESULTS.GRANTED) {
      return { errorCode: 'permission', errorMessage: 'Autorise la caméra dans les réglages du téléphone.' };
    }
  }

  return launchCamera(options);
}
